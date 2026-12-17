<?php

namespace Tests\Feature;

use App\Jobs\ProcessPurchaseImport;
use App\Models\Product;
use App\Models\PurchaseImport;
use App\Services\InvoiceExtractor;
use App\Services\PurchaseCredits;
use Dompdf\Dompdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\Process\ExecutableFinder;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class PurchaseImportTest extends TestCase
{
    use InteractsWithCompanyAccess, RefreshDatabase;

    private int $business;

    private string $base = '/app/purchase/imports';

    protected function setUp(): void
    {
        parent::setUp();
        config(['purchase_imports.enabled' => true]);
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->loginCompany();
    }

    private function loginCompany(int $role = 1): void
    {
        $this->business = DB::table('companies')->insertGetId(['name' => 'Import tenant '.Str::random(6)]);
        $user = $this->createAccessibleUser($this->business, ['role_id' => $role]);
        $this->actingAs($user)->withSession(['business_id' => $this->business]);
    }

    private function upload(?string $key = null): PurchaseImport
    {
        $text = "Supplier,Mobile,Invoice No,Date,Product,Qty,Unit,Rate,GST,Discount,Grand Total\nDemo,9876543210,A10,2026-12-10,Oil,5,PACK,50,5,0,263";
        $response = $this->postJson($this->base, ['key' => $key ?: (string) Str::uuid(),
            'files' => [UploadedFile::fake()->createWithContent('oil.csv', $text)]])->assertOk();

        return PurchaseImport::findOrFail($response->json('id'));
    }

    private function process(PurchaseImport $bill): PurchaseImport
    {
        $job = new ProcessPurchaseImport($this->business, $bill->id, $bill->attempt);
        $job->handle(app(InvoiceExtractor::class), app(PurchaseCredits::class));

        return $bill->refresh();
    }

    public function test_review_calculates_gst_and_posts_only_once(): void
    {
        $b = $this->business;
        $branch = DB::table('branches')->insertGetId(['business_id' => $b, 'name' => 'Main', 'code' => 'MAIN', 'status' => 'active']);
        $warehouse = DB::table('warehouses')->insertGetId(['business_id' => $b, 'branch_id' => $branch, 'name' => 'Store', 'code' => 'ST', 'status' => 'active']);
        $supplier = DB::table('suppliers')->insertGetId(['business_id' => $b, 'supplier_name' => 'Demo', 'name' => 'Demo', 'mobile' => '9876543210', 'status' => 'active']);
        $product = Product::create(['business_id' => $b, 'company_id' => $b, 'name' => 'Oil', 'sku' => 'OIL', 'unit' => 'LTR', 'product_type' => 'goods',
            'item_type' => 'stock', 'status' => 'active', 'sale_packs' => json_encode([['quantity' => 0.5, 'label' => '500ml', 'pack_price' => 100]])]);
        $bill = $this->process($this->upload());
        $this->assertSame('ready', $bill->status);
        $data = $bill->extraction['fields'];
        $data['items'][0]['packing'] = '500ml';
        $url = "$this->base/$bill->id";
        $this->postJson("$url/preview", $data)->assertOk()->assertJsonPath('supplier_id', $supplier)
            ->assertJsonPath('items.0.product_id', $product->id)->assertJsonPath('items.0.factor', 0.5);
        $data['items'][0] += ['product_id' => $product->id, 'factor' => 0.5, 'learn' => true];
        $data += ['branch_id' => $branch, 'warehouse_id' => $warehouse, 'supplier_id' => $supplier, 'purchase_type' => 'credit',
            'tax_type' => 'intrastate', 'taxable_amount' => 250, 'cgst_amount' => 6.25, 'sgst_amount' => 6.25, 'igst_amount' => 0, 'round_off' => 0.5];
        $this->postJson("$url/submit", $data)->assertStatus(422);
        $data['reviewed'] = true;
        $invalid = $data;
        $invalid['items'][0]['factor'] = 1;
        $this->postJson("$url/submit", $invalid)->assertUnprocessable();
        $invalid['items'][0]['unit'] = 'unknown';
        $this->postJson("$url/submit", $invalid)->assertUnprocessable();
        $invalid = $data;
        $invalid['cgst_amount'] = 0;
        $this->postJson("$url/submit", $invalid)->assertUnprocessable();
        $this->postJson("$url/submit", array_replace($data, ['grand_total' => 264]))->assertStatus(422);
        $this->assertDatabaseCount('stock_ledgers', 0);
        $id = $this->postJson("$url/submit", $data)->assertOk()->json('voucher_id');
        $this->postJson("$url/submit", $data)->assertOk()->assertJsonPath('voucher_id', $id);
        $this->assertDatabaseCount('stock_ledgers', 1);
        $this->assertDatabaseHas('stock_ledgers', ['business_id' => $b, 'quantity_in' => 2.5]);
        $this->assertDatabaseCount('purchase_import_aliases', 1);
        $second = $this->process($this->upload());
        $this->assertTrue($second->duplicate);
        $this->postJson("$this->base/$second->id/preview",$data)->assertOk()
            ->assertJsonPath('items.0.learned',true)->assertJsonCount(1,'duplicates')
            ->assertJson(fn ($json) => $json->where('items.0.previous',fn ($v) => (float)$v === 100.0)->etc());
        $this->postJson("$this->base/$second->id/submit", $data)->assertStatus(422);
        $this->assertDatabaseCount('purchase_vouchers', 1);
        $this->assertDatabaseHas('order_notifications',['business_id'=>$b,'document_id'=>$bill->id,'event_name'=>'Submitted']);
    }

    public function test_private_upload_history_replay_export_and_isolation(): void
    {
        $key = (string) Str::uuid();
        $bill = $this->upload($key);
        $this->assertSame($bill->id, $this->upload($key)->id);
        Queue::assertPushed(ProcessPurchaseImport::class, 1);
        $this->process($bill);
        $this->getJson($this->base)->assertOk()->assertJsonPath('summary.uploaded', 1);
        $this->getJson("$this->base/$bill->id")->assertOk()->assertJsonMissingPath('files.0.path');
        $this->get("$this->base/$bill->id/files/0")->assertOk();
        foreach (['csv', 'xlsx'] as $format) {
            $file = $this->get("$this->base/export?report=history&format=$format")->assertOk()->streamedContent();
            $this->assertStringContainsString($format === 'csv' ? 'oil.csv' : 'PK', $file);
        }
        $this->loginCompany();
        $this->getJson("$this->base/$bill->id/files/0")->assertNotFound();
        $this->getJson("$this->base/$bill->id")->assertNotFound();
        $this->getJson($this->base)->assertJsonPath('summary.uploaded', 0);
        $this->loginCompany(5);
        $this->getJson($this->base)->assertForbidden();
        $this->postJson("$this->base/pricing", [])->assertForbidden();
    }

    public function test_wallet_verified_replay_partial_usage_and_failure_release(): void
    {
        config(['purchase_imports.gateway' => ['url' => 'https://mock.invalid', 'key' => 'test', 'secret' => str_repeat('x', 32)]]);
        $id = (string) Str::uuid();
        $this->postJson("$this->base/pricing", ['normal' => 2, 'advanced' => 4, 'packages' => [['credits' => 10, 'paise' => 2000]]])->assertOk();
        $details = ['order_id' => $id, 'method' => 'upi', 'currency' => 'INR', 'paise' => 2000];
        Http::fake(['*/checkout' => Http::response($details + ['upi' => 'upi://pay?pa=test@invalid&cu=INR&am=20.00']),
            '*/verify' => Http::response($details + ['transaction_id' => 'test-tx', 'status' => 'paid'])]);
        $this->postJson("$this->base/payment", ['id' => $id, 'action' => 'checkout', 'package' => 0, 'credits' => 10, 'paise' => 2000])->assertOk();
        $credits = app(PurchaseCredits::class);
        $this->assertSame(0, $credits->wallet($this->business)['balance']);
        $this->postJson('/api/purchase-credits/webhook', ['order_id' => $id])->assertForbidden();
        $body = json_encode(['order_id' => $id]);
        $time = (string) time();
        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/api/purchase-credits/webhook', ['order_id' => $id], ['X-Timestamp' => $time,
                'X-Signature' => hash_hmac('sha256', $time.'.'.$body, str_repeat('x', 32))])->assertNoContent();
        }
        $this->get("$this->base/receipts/$id")->assertOk()->assertSee('test-tx');
        $bill = $this->upload();
        $credits->reserve($bill, auth()->id(), 8);
        $credits->reserve($bill, auth()->id(), 8);
        $credits->settle($bill, 4);
        $credits->settle($bill, 4);
        $bill->increment('attempt');
        $credits->reserve($bill, auth()->id(), 5);
        $credits->settle($bill, 0);
        $this->assertSame(['balance' => 6, 'reserved' => 0], $credits->wallet($this->business));
        $bill->increment('attempt');
        $this->expectException(ValidationException::class);
        $credits->reserve($bill, auth()->id(), 7);
    }

    public function test_excel_ditto_hindi_and_multifile_failure_retry(): void
    {
        $source = new Spreadsheet;
        $source->getActiveSheet()->fromArray([['Product', 'Qty', 'Unit', 'Rate'], ['Rice', 1, 'KG', 30], ['〃', 2, 'KG', 28]]);
        ob_start();
        (new Xlsx($source))->save('php://output');
        $bytes = ob_get_clean();
        $post = fn ($files) => $this->postJson($this->base, ['key' => (string) Str::uuid(), 'files' => $files]);
        $post([UploadedFile::fake()->createWithContent('invalid.pdf', 'not a PDF')])->assertUnprocessable();
        $post([UploadedFile::fake()->createWithContent('invalid.xlsx', 'not a sheet')])->assertUnprocessable();
        $id = $post([UploadedFile::fake()->createWithContent('input.xlsx', $bytes)])->assertOk()->json('id');
        $bill = $this->process(PurchaseImport::findOrFail($id));
        $this->assertSame('Rice', $bill->extraction['fields']['items'][1]['name']);
        $this->assertTrue($bill->extraction['fields']['items'][1]['ditto']);
        $this->assertSame('दाल', app(InvoiceExtractor::class)->text("विक्रेता: शर्मा\nदाल 2 KG 25 50")['items'][0]['name']);
        config(['purchase_imports.tesseract' => 'nonexistent-test-tool']);
        $id = $post([UploadedFile::fake()->image('a.png'), UploadedFile::fake()->image('b.jpg')])->assertOk()->json('id');
        $scan = $this->process(PurchaseImport::findOrFail($id));
        $this->assertSame(2, $scan->pages);
        $this->assertSame('failed', $scan->status);
        $this->postJson("$this->base/$id/retry", ['mode' => 'local', 'attempt' => 1])->assertOk();
        $this->postJson("$this->base/$id/retry", ['mode' => 'local', 'attempt' => 1])->assertConflict();
        $this->assertDatabaseCount('stock_ledgers', 0);
    }

    public function test_new_supplier_and_product_are_atomic_and_only_learn_after_approval(): void
    {
        $bill = $this->process($this->upload());
        $url = "$this->base/$bill->id/submit";
        $data = ['reviewed' => true, 'invoice_number' => 'N-1', 'invoice_date' => '2026-11-21', 'supplier_name' => 'New Vendor',
            'create_supplier' => true, 'mobile' => '9876543212', 'city' => 'Jaipur', 'tax_type' => 'exempt', 'purchase_type' => 'credit',
            'taxable_amount' => 100, 'cgst_amount' => 0, 'sgst_amount' => 0, 'igst_amount' => 0, 'round_off' => 0, 'grand_total' => 110,
            'items' => [['name' => 'Salt', 'unit' => 'KG', 'quantity' => 2, 'rate' => 50, 'discount_value' => 0, 'gst_rate' => 0, 'factor' => 1,
                'learn' => true, 'create_product' => true, 'confirm_new' => true,
                'new_product' => ['sku' => 'SALT-1', 'unit' => 'KG', 'selling_price' => 60, 'taxability' => 'exempt']]]];
        $this->postJson($url, $data)->assertUnprocessable();
        $this->assertDatabaseMissing('products', ['sku' => 'SALT-1']);
        $this->assertDatabaseMissing('suppliers', ['supplier_name' => 'New Vendor']);
        $this->assertDatabaseCount('purchase_import_aliases', 0);
        $data['grand_total'] = 100;
        $this->postJson($url, $data)->assertOk();
        $this->assertDatabaseHas('products', ['sku' => 'SALT-1', 'business_id' => $this->business]);
        $this->assertDatabaseCount('purchase_import_aliases', 1);
        $this->assertDatabaseHas('stock_ledgers', ['quantity_in' => 2]);
    }

    public function test_cloud_fallback_requires_approval_and_charges_only_successful_pages(): void
    {
        config(['purchase_imports.cloud' => [
            ['url' => 'https://one.invalid/read', 'key' => 'mock'], ['url' => 'https://two.invalid/read', 'key' => 'mock'],
        ], 'purchase_imports.defaults.mode' => 'hybrid', 'purchase_imports.tesseract' => 'not-installed']);
        Http::fake(['one.invalid/*' => Http::response([], 503), 'two.invalid/*' => Http::sequence()
            ->push(['supplier_name' => 'Test', 'items' => [['name' => 'Rice', 'quantity' => 1]], 'confidence' => 90])->push([], 502)]);
        $this->postJson("$this->base/pricing", ['normal' => 2, 'advanced' => 3, 'packages' => [['credits' => 10, 'paise' => 500]]])->assertOk();
        DB::table('purchase_credit_wallets')->insert(['business_id' => $this->business, 'balance' => 10]);
        $id = $this->postJson($this->base, ['key' => (string) Str::uuid(), 'files' => [
            UploadedFile::fake()->image('first.png'), UploadedFile::fake()->image('second.png'),
        ]])->assertOk()->json('id');
        $this->process(PurchaseImport::findOrFail($id));
        $data = ['attempt' => 1, 'mode' => 'normal', 'estimate' => 4, 'pages' => [0, 1]];
        $this->postJson("$this->base/$id/retry", $data)->assertUnprocessable();
        Http::assertNothingSent();
        $this->postJson("$this->base/$id/retry", $data + ['approved' => true])->assertOk();
        $credits = app(PurchaseCredits::class);
        $this->assertSame(4, $credits->wallet($this->business)['reserved']);
        Queue::assertPushed(ProcessPurchaseImport::class, function ($job) use ($credits) {
            if ($job->attempt !== 2) {
                return false;
            }
            $job->handle(app(InvoiceExtractor::class), $credits);
            $job->handle(app(InvoiceExtractor::class), $credits);

            return true;
        });
        $this->assertSame(['balance' => 8, 'reserved' => 0], $credits->wallet($this->business));
        Http::assertSentCount(4);
    }

    public function test_digital_pdf_keeps_pages_in_one_record(): void
    {
        $reader = (new ExecutableFinder)->find('pdftotext');
        if (! $reader && is_file('C:/Program Files/Git/mingw64/bin/pdftotext.exe')) {
            $reader = 'C:/Program Files/Git/mingw64/bin/pdftotext.exe';
        }
        if (! $reader) {
            $this->markTestSkipped('pdftotext is required');
        }
        config(['purchase_imports.pdftotext' => $reader]);
        $pdf = new Dompdf;
        $pdf->loadHtml('<p>Supplier: Demo</p><p>Invoice No: PDF42</p><p>Oil 5 LTR 50 250</p><div style="page-break-before:always">Rice 2 KG 50 100<p>Grand Total: 350</p></div>');
        $pdf->render();
        $id = $this->postJson($this->base, ['key' => (string) Str::uuid(), 'files' => [
            UploadedFile::fake()->createWithContent('invoice.pdf', $pdf->output()),
        ]])->assertOk()->json('id');
        $bill = $this->process(PurchaseImport::findOrFail($id));
        $this->assertSame(2, $bill->pages);
        $this->assertSame('PDF42', $bill->extraction['fields']['invoice_number']);
        $this->assertCount(2, $bill->extraction['fields']['items']);
    }

    public function test_archive_checks_original_and_preserves_active_files_by_default(): void
    {
        $archive = Storage::fake('purchase_archive');
        config(['purchase_imports.archive' => 'purchase_archive', 'filesystems.disks.purchase_archive.visibility' => 'private']);
        $bill = $this->process($this->upload());
        $this->artisan('purchase-imports:archive', ['business' => $this->business])->assertSuccessful();
        $copy = "purchase-archive/$this->business/$bill->id/0.csv";
        $this->assertSame(Storage::disk('local')->get($bill->files[0]['path']), $archive->get($copy));
        $this->assertCount(2, $archive->allFiles());
        $this->assertNull($bill->fresh()->purged_at);
    }

    public function test_department_policy_and_settings_are_scoped_to_current_company(): void
    {
        $enabled = config('purchase_imports.defaults');
        $enabled['permissions']=['history','wallet'];
        $this->postJson("$this->base/settings",$enabled)->assertOk();
        $user=$this->createAccessibleUser($this->business,['role_id'=>5]);
        $this->actingAs($user);
        $this->getJson($this->base)->assertOk()->assertJsonPath('wallet.balance',0);
        $this->getJson("$this->base/usage")->assertForbidden();
        $this->postJson("$this->base/1/submit",['reviewed'=>true])->assertForbidden();
        $this->postJson("$this->base/payment",[])->assertForbidden();
        $this->postJson("$this->base/settings",$enabled)->assertForbidden();
        $this->loginCompany(5);
        $this->getJson($this->base)->assertForbidden();
        config(['purchase_imports.enabled'=>false]);
        $this->getJson($this->base)->assertNotFound();
    }

    public function test_refund_is_held_until_gateway_confirms_and_is_idempotent(): void
    {
        config(['purchase_imports.gateway' => ['url' => 'https://mock.invalid', 'key' => 'test', 'secret' => str_repeat('x', 32)]]);
        $id = (string) Str::uuid();
        $details = ['order_id' => $id, 'method' => 'upi', 'currency' => 'INR', 'paise' => 10000, 'transaction_id' => 'ref-123'];
        DB::table('purchase_credit_payments')->insert(['business_id' => $this->business, 'id' => $id, 'status' => 'pending',
            'credits' => 20, 'user_id' => auth()->id(), 'paise' => 10000, 'created_at' => now(), 'updated_at' => now()]);
        Http::fake(['*/refund' => Http::response($details), '*/verify' => Http::sequence()
            ->push($details + ['status' => 'paid'])->push($details + ['status' => 'paid'])
            ->push($details + ['status' => 'refunded', 'refund_id' => 'refund123'])->push($details + ['status' => 'refunded', 'refund_id' => 'refund123'])]);
        $send = fn ($action) => $this->postJson("$this->base/payment", ['id' => $id, 'action' => $action])->assertOk();
        $send('verify');
        $send('request');
        $send('approve');
        $credits = app(PurchaseCredits::class);
        $this->assertSame(['balance' => 20, 'reserved' => 20],$credits->wallet($this->business));
        $send('verify');
        $send('verify');
        $this->assertSame(['balance' => 0, 'reserved' => 0],$credits->wallet($this->business));
        $this->assertDatabaseCount('purchase_credit_entries',3);
    }
}
