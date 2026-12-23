<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\GstReturnService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Amount-only credit notes, debit notes on customers, and the printed debit note for a purchase return. */
class SalesNotesTest extends TestCase
{
    use RefreshDatabase;

    private int $biz;
    private int $branch;
    private int $warehouse;
    private int $customer;
    private Product $product;
    private int $sale;
    private int $line;

    protected function setUp(): void
    {
        parent::setUp();
        $this->biz = DB::table('companies')->insertGetId(['name' => 'Hill Traders', 'gstin' => '05AAAAA0000A1Z5', 'state' => 'Uttarakhand', 'created_at' => now(), 'updated_at' => now()]);
        $user = User::factory()->create(['role_id' => 1, 'is_active' => 1, 'status' => 'active']);
        $this->branch = DB::table('branches')->insertGetId(['business_id' => $this->biz, 'name' => 'Main', 'code' => 'MAIN', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->warehouse = DB::table('warehouses')->insertGetId(['business_id' => $this->biz, 'branch_id' => $this->branch, 'name' => 'Store', 'code' => 'ST', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->customer = DB::table('customers')->insertGetId(['business_id' => $this->biz, 'company_id' => $this->biz, 'name' => 'Haridwar Mart', 'customer_name' => 'Haridwar Mart',
            'customer_type' => 'business', 'gstin' => '05BBBBB1111B1Z5', 'status' => 'active', 'credit_limit' => 10000000, 'created_at' => now(), 'updated_at' => now()]);
        $this->product = Product::query()->create(['business_id' => $this->biz, 'company_id' => $this->biz, 'name' => 'Herbal Soap', 'sku' => 'SOAP', 'status' => 'active']);
        $this->actingAs($user)->withSession(['business_id' => $this->biz]);
        $this->postJson('/app/inventory/opening-stock', ['branch_id' => $this->branch, 'warehouse_id' => $this->warehouse, 'opening_date' => date('Y-m-d'), 'status' => 'posted',
            'items' => [['product_id' => $this->product->id, 'quantity' => 50, 'purchase_cost' => 20]]])->assertCreated();
        $this->sale = $this->postJson('/app/sales/invoices', [
            'branch_id' => $this->branch, 'warehouse_id' => $this->warehouse, 'customer_id' => $this->customer, 'invoice_date' => date('Y-m-d'),
            'sale_type' => 'credit', 'invoice_type' => 'tax_invoice', 'tax_type' => 'intrastate', 'status' => 'approved',
            'items' => [['product_id' => $this->product->id, 'quantity' => 10, 'selling_rate' => 100, 'gst_rate' => 18, 'hsn_code' => '3401']],
        ])->assertCreated()->json('sale.id');
        $this->line = (int) DB::table('sales_items')->where('sales_voucher_id', $this->sale)->value('id');
    }

    private function ledgerBalance(): float
    {
        return round((float) DB::table('journal_entries')->join('journal_vouchers', 'journal_vouchers.id', '=', 'journal_entries.journal_voucher_id')
            ->where('journal_entries.customer_id', $this->customer)->selectRaw('SUM(debit_amount) - SUM(credit_amount) as b')->value('b'), 2);
    }

    public function test_amount_only_credit_note_reduces_the_invoice_without_moving_stock(): void
    {
        $stockRows = DB::table('stock_ledgers')->count();
        $this->getJson("/app/sales/notes/invoices/{$this->sale}")->assertOk()->assertJsonPath('lines.0.creditable', 1000);

        $note = $this->postJson('/app/sales/notes/credit', ['sales_voucher_id' => $this->sale, 'note_date' => date('Y-m-d'), 'reason' => 'Rate difference',
            'lines' => [['sales_item_id' => $this->line, 'amount' => 100]]])->assertCreated()->json('note');
        $this->assertSame(118.0, (float) $note['grand_total']);
        $this->assertSame(9.0, (float) DB::table('sales_return_vouchers')->where('id', $note['id'])->value('cgst_amount'));
        $this->assertSame('value_adjustment', DB::table('sales_return_vouchers')->where('id', $note['id'])->value('return_type'));
        $this->assertSame(1062.0, (float) DB::table('sales_vouchers')->where('id', $this->sale)->value('balance_amount'));
        $this->assertSame($stockRows, DB::table('stock_ledgers')->count());
        $this->assertSame(1062.0, $this->ledgerBalance());

        $print = $this->get("/app/sales/notes/credit/{$note['id']}/print")->assertOk()->getContent();
        $this->assertStringContainsString('Credit Note', $print);
        $this->assertStringContainsString('Rate difference', $print);
        $this->assertStringNotContainsString('<th>Qty</th>', $print);
        $this->assertStringContainsString('Credit Note', $this->get("/app/sales/returns/{$note['id']}/print")->getContent());

        // Only Rs. 900 of the line's value is left to credit.
        $this->postJson('/app/sales/notes/credit', ['sales_voucher_id' => $this->sale, 'note_date' => date('Y-m-d'), 'reason' => 'Discount',
            'lines' => [['sales_item_id' => $this->line, 'amount' => 950]]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.amount');

        $this->getJson('/app/sales/notes/list')->assertOk()->assertJsonPath('notes.0.number', $note['number'])->assertJsonPath('notes.0.type', 'credit');
        $gst = app(GstReturnService::class)->build($this->biz, date('Y-m-01'), date('Y-m-t'));
        $this->assertSame(81.0, $gst['gstr3b']['net_outward']['cgst']);

        // Reversing it (from this page it uses the sales return reversal) reopens the invoice.
        $this->postJson("/app/sales/returns/{$note['id']}/reverse", ['remarks' => 'Wrong rate'])->assertOk();
        $this->assertSame(1180.0, (float) DB::table('sales_vouchers')->where('id', $this->sale)->value('balance_amount'));
        $this->assertSame(1180.0, $this->ledgerBalance());
    }

    public function test_debit_note_adds_to_what_the_customer_owes_and_to_gst(): void
    {
        $note = $this->postJson('/app/sales/notes/debit', ['sales_voucher_id' => $this->sale, 'note_date' => date('Y-m-d'), 'reason' => 'Freight charged later',
            'lines' => [['sales_item_id' => $this->line, 'amount' => 200, 'description' => 'Freight']]])->assertCreated()->json('note');
        $this->assertStringStartsWith('DN-', $note['number']);
        $this->assertSame(236.0, (float) $note['grand_total']);
        $this->assertSame(1416.0, $this->ledgerBalance());

        $print = $this->get("/app/sales/notes/debit/{$note['id']}/print")->assertOk()->getContent();
        $this->assertStringContainsString('Debit Note', $print);
        $this->assertStringContainsString('Freight', $print);
        $this->assertStringContainsString('Two Hundred Thirty Six', $print);

        $service = app(GstReturnService::class);
        $gst = $service->build($this->biz, date('Y-m-01'), date('Y-m-t'));
        $this->assertSame(1, $gst['gstr1']['counts']['debit_notes']);
        $this->assertSame(108.0, $gst['gstr3b']['net_outward']['cgst']);
        $json = $service->gstr1Json($gst);
        $this->assertSame('D', $json['cdnr'][0]['nt'][0]['ntty']);
        $this->assertSame($note['number'], $json['cdnr'][0]['nt'][0]['nt_num']);
        $this->assertSame(18.0, (float) $json['cdnr'][0]['nt'][0]['itms'][0]['itm_det']['rt']);
        $this->assertContains(4, array_column($json['doc_issue']['doc_det'], 'doc_num'));

        // A debit note lets a later credit note go beyond the original line value by that much.
        $this->getJson("/app/sales/notes/invoices/{$this->sale}")->assertJsonPath('lines.0.creditable', 1200);

        $this->postJson("/app/sales/notes/debit/{$note['id']}/reverse", ['remarks' => 'Raised by mistake'])->assertOk()->assertJsonPath('note.status', 'reversed');
        $this->assertSame(1180.0, $this->ledgerBalance());
        $this->assertSame(0, $service->build($this->biz, date('Y-m-01'), date('Y-m-t'))['gstr1']['counts']['debit_notes']);
        $this->postJson("/app/sales/notes/debit/{$note['id']}/reverse", ['remarks' => 'Again'])->assertUnprocessable();
    }

    public function test_a_note_needs_a_line_of_the_chosen_posted_invoice(): void
    {
        $this->postJson('/app/sales/notes/debit', ['sales_voucher_id' => $this->sale, 'note_date' => date('Y-m-d'), 'reason' => 'x',
            'lines' => [['sales_item_id' => 999999, 'amount' => 10]]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.sales_item_id');
        $this->postJson('/app/sales/notes/credit', ['sales_voucher_id' => $this->sale, 'note_date' => date('Y-m-d'), 'reason' => 'x', 'lines' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('lines');
    }

    public function test_purchase_return_prints_as_a_debit_note_to_the_supplier(): void
    {
        $supplier = DB::table('suppliers')->insertGetId(['business_id' => $this->biz, 'supplier_name' => 'Ganga Chemicals', 'name' => 'Ganga Chemicals', 'gstin' => '05CCCCC2222C1Z5',
            'billing_address' => 'Roorkee', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $return = DB::table('purchase_return_vouchers')->insertGetId(['business_id' => $this->biz, 'branch_id' => $this->branch, 'warehouse_id' => $this->warehouse,
            'supplier_id' => $supplier, 'voucher_number' => 'PR-2026-00007', 'return_date' => date('Y-m-d'), 'supplier_debit_note_number' => 'GC/DN/4',
            'reason' => 'Leaking bottles', 'return_type' => 'direct_return', 'tax_type' => 'intrastate', 'taxable_amount' => 200, 'cgst_amount' => 18, 'sgst_amount' => 18,
            'grand_total' => 236, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('purchase_return_items')->insert(['purchase_return_voucher_id' => $return, 'product_id' => $this->product->id, 'quantity' => 10, 'purchase_rate' => 20,
            'taxable_amount' => 200, 'gst_rate' => 18, 'cgst_amount' => 18, 'sgst_amount' => 18, 'line_total' => 236, 'created_at' => now(), 'updated_at' => now()]);

        $print = $this->get("/app/purchase/returns/{$return}/print")->assertOk()->getContent();
        foreach (['Debit Note', 'PR-2026-00007', 'Ganga Chemicals', '05CCCCC2222C1Z5', 'GC/DN/4', 'Leaking bottles', 'Herbal Soap', '<th>Qty</th>'] as $text) {
            $this->assertStringContainsString($text, $print);
        }
    }
}
