<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\SalesVoucher;
use App\Services\InvoiceDocumentRenderer;
use App\Services\ProformaService;
use App\Services\SalesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class ProformaTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    protected function beforeRefreshingDatabase(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts));
        }
    }

    public function test_totals_include_tax_both_ways_and_nothing_is_posted(): void
    {
        [$customerId, $productId] = $this->fixture();

        $saved = app(ProformaService::class)->save($this->payload($customerId, $productId, [
            'discount_type' => 'percentage', 'discount_value' => 10, 'shipping_amount' => 50,
        ]));

        // 2 x 100 + 18% = 236 (taxable 200); 1 x 118 including tax = 118 (taxable 100).
        // 10% bill discount: taxable 270, GST 48.60, shipping 50, total 368.60 rounded to 369.
        $this->assertSame('PI-' . date('Y') . '-00001', $saved->quotation_number);
        $this->assertEquals(270, (float) $saved->taxable_amount);
        $this->assertEquals(48.60, round((float) $saved->cgst + (float) $saved->sgst + (float) $saved->igst, 2));
        $this->assertEquals(369, (float) $saved->grand_total);
        $this->assertSame('8MM x 50 PC x 100 PKT', $saved->items->first()->description);
        $this->assertSame(0, SalesVoucher::query()->count());
        $this->assertSame(0, DB::table('stock_ledgers')->count());
        $this->assertSame(0, DB::table('journal_vouchers')->count());

        $html = app(InvoiceDocumentRenderer::class)->renderSalesInvoice(app(ProformaService::class)->document($saved));
        $this->assertStringContainsString('Proforma Invoice', $html);
        $this->assertStringContainsString('8MM x 50 PC x 100 PKT', $html);
        $this->assertStringContainsString('Rs. 369.00', $html);
        $this->assertStringNotContainsString('Tax Invoice</h1>', $html);
        $this->assertStringNotContainsString('<td>Received</td>', $html);

        $other = app(ProformaService::class)->save($this->payload($customerId, $productId, ['tax_type' => 'interstate']));
        $this->assertSame('PI-' . date('Y') . '-00002', $other->quotation_number);
        $this->assertEquals(54, (float) $other->igst);
        $this->assertEquals(0, (float) $other->cgst);
        $this->assertStringContainsString('IGST', app(InvoiceDocumentRenderer::class)->renderSalesInvoice(app(ProformaService::class)->document($other)));
        // A tax type chosen by hand stays chosen when the proforma is edited; an automatic one stays automatic.
        $this->assertSame('interstate', app(ProformaService::class)->present($other)['tax_type']);
        $this->assertSame('', app(ProformaService::class)->present(app(ProformaService::class)->find($saved->id))['tax_type']);
    }

    public function test_preview_shows_the_unsaved_form_and_keeps_nothing(): void
    {
        [$customerId, $productId] = $this->fixture();

        $document = app(ProformaService::class)->preview($this->payload($customerId, $productId, ['shipping_amount' => 50]));

        $this->assertSame('PREVIEW', $document['invoice_number']);
        $this->assertEquals(404, (float) $document['grand_total']);
        $this->assertStringContainsString('Proforma Invoice', app(InvoiceDocumentRenderer::class)->renderSalesInvoice($document));
        $this->assertSame(0, Quotation::query()->count());
        $this->assertSame(0, DB::table('order_status_histories')->count());
    }

    public function test_one_proforma_makes_one_draft_invoice_with_the_same_total_until_it_is_cancelled(): void
    {
        [$customerId, $productId] = $this->fixture();
        $service = app(ProformaService::class);
        $proforma = $service->save($this->payload($customerId, $productId, ['discount_type' => 'amount', 'discount_value' => 30, 'shipping_amount' => 20]));

        $invoice = $service->convertToInvoice($proforma->id);

        $this->assertSame('draft', $invoice->status);
        $this->assertSame($proforma->quotation_number, $invoice->reference_number);
        $this->assertEquals((float) $proforma->grand_total, (float) $invoice->grand_total);
        $this->assertSame('8MM x 50 PC x 100 PKT', app(SalesService::class)->present($invoice->fresh())['items'][0]['remarks']);
        $this->assertSame(0, DB::table('stock_ledgers')->count());
        $this->assertSame('converted', $service->present($service->find($proforma->id))['status']);
        $this->assertRejected(fn () => $service->convertToInvoice($proforma->id));
        $this->assertRejected(fn () => $service->save($this->payload($customerId, $productId), $proforma->id));
        $this->assertRejected(fn () => $service->setStatus($proforma->id, 'cancelled'));

        // Saving the draft again, as the edit screen and a recalled held bill do, keeps the link and item detail.
        $sales = app(SalesService::class);
        $saved = $sales->update($invoice->fresh(), json_decode(json_encode($sales->present($invoice->fresh())), true));
        $this->assertSame($proforma->quotation_number, $saved->reference_number);
        $this->assertSame('8MM x 50 PC x 100 PKT', $sales->present($saved)['items'][0]['remarks']);
        $this->assertEquals((float) $proforma->grand_total, (float) $saved->grand_total);

        $invoice->update(['status' => 'cancelled']);

        $this->assertSame('sent', $service->present($service->find($proforma->id))['status']);
        $this->assertSame(1, $service->list(['status' => 'open'])['cards']['open']['count']);
        $this->assertSame(0, $service->list(['status' => 'converted'])['meta']['total']);

        $this->assertNotSame($invoice->id, $service->convertToInvoice($proforma->id)->id);
    }

    public function test_screen_endpoints_and_another_business_cannot_reach_it(): void
    {
        [$customerId, $productId, $user] = $this->fixture();

        $id = $this->actingAs($user)->postJson('/app/sales/proforma', $this->payload($customerId, $productId))
            ->assertCreated()->json('proforma.id');
        $this->actingAs($user)->getJson('/app/sales/proforma/list?status=open')
            ->assertOk()->assertJsonPath('cards.open.count', 1)->assertJsonPath('proformas.0.customer_name', 'Acme Customer');
        $this->actingAs($user)->get("/app/sales/proforma/{$id}/print")->assertOk()->assertSee('Proforma Invoice');
        $this->actingAs($user)->postJson("/app/sales/proforma/{$id}/status", ['status' => 'cancelled'])->assertOk();
        $this->actingAs($user)->postJson("/app/sales/proforma/{$id}/invoice")->assertStatus(422);

        $otherBusiness = DB::table('companies')->insertGetId(['name' => 'Other', 'created_at' => now(), 'updated_at' => now()]);
        $stranger = $this->createAccessibleUser($otherBusiness, ['role_id' => 2]);
        Auth::login($stranger);
        session(['business_id' => $otherBusiness]);
        $this->actingAs($stranger)->getJson("/app/sales/proforma/{$id}")->assertNotFound();
        $this->assertSame(1, Quotation::query()->count());
    }

    public function test_sales_and_staff_logins_can_use_it_and_a_purchase_login_cannot(): void
    {
        [$customerId, $productId] = $this->fixture();
        $businessId = (int) session('business_id');

        foreach ([3, 4] as $role) {
            $user = $this->createAccessibleUser($businessId, ['role_id' => $role]);
            $this->actingAs($user)->postJson('/app/sales/proforma', $this->payload($customerId, $productId))->assertCreated();
        }
        $buyer = $this->createAccessibleUser($businessId, ['role_id' => 5]);
        $this->actingAs($buyer)->getJson('/app/sales/proforma/list')->assertForbidden();
    }

    private function assertRejected(callable $action): void
    {
        try {
            $action();
            $this->fail('This should have been refused.');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }
    }

    private function payload(int $customerId, int $productId, array $extra = []): array
    {
        return array_merge([
            'customer_id' => $customerId,
            'quotation_date' => now()->toDateString(),
            'valid_until' => now()->addDays(15)->toDateString(),
            'status' => 'sent',
            'items' => [
                ['product_id' => $productId, 'quantity' => 2, 'unit_price' => 100, 'gst_rate' => 18, 'tax_inclusive' => false, 'description' => '8MM x 50 PC x 100 PKT'],
                ['product_id' => $productId, 'quantity' => 1, 'unit_price' => 118, 'gst_rate' => 18, 'tax_inclusive' => true],
            ],
        ], $extra);
    }

    private function fixture(): array
    {
        $businessId = DB::table('companies')->insertGetId(['name' => 'Bill IQ Test', 'created_at' => now(), 'updated_at' => now()]);
        $user = $this->createAccessibleUser($businessId, ['role_id' => 1]);
        $branch = DB::table('branches')->insertGetId(['business_id' => $businessId, 'name' => 'Main', 'code' => 'MAIN', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('warehouses')->insert(['business_id' => $businessId, 'branch_id' => $branch, 'name' => 'Store', 'code' => 'ST', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $customer = DB::table('customers')->insertGetId(['company_id' => $businessId, 'name' => 'Acme Customer', 'business_id' => $businessId, 'customer_name' => 'Acme Customer', 'mobile' => '9999999999', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $product = Product::query()->create(['business_id' => $businessId, 'company_id' => $businessId, 'name' => 'Paper Straw', 'sku' => 'STR-1', 'product_type' => 'goods', 'item_type' => 'stock', 'track_inventory' => true, 'tracking_type' => 'none', 'status' => 'active']);
        $this->grantCompanyAccess($user, $businessId, 'owner');
        Auth::login($user);
        session(['business_id' => $businessId]);

        return [$customer, $product->id, $user];
    }
}
