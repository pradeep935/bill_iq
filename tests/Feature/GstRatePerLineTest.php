<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\GstReturnService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A bill with items at different GST rates must keep each line's own rate all the way into GST Returns. */
class GstRatePerLineTest extends TestCase
{
    use RefreshDatabase;

    public function test_mixed_rate_invoice_keeps_each_line_rate_in_gst_returns(): void
    {
        $biz = DB::table('companies')->insertGetId(['name' => 'Rate Co', 'gstin' => '05AAAAA0000A1Z5', 'created_at' => now(), 'updated_at' => now()]);
        $user = User::factory()->create(['role_id' => 1, 'is_active' => 1, 'status' => 'active']);
        $branch = DB::table('branches')->insertGetId(['business_id' => $biz, 'name' => 'Main', 'code' => 'MAIN', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $wh = DB::table('warehouses')->insertGetId(['business_id' => $biz, 'branch_id' => $branch, 'name' => 'Store', 'code' => 'ST', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $dal = Product::query()->create(['business_id' => $biz, 'company_id' => $biz, 'name' => 'Moong Dhuli', 'sku' => 'DAL', 'status' => 'active']);
        $soap = Product::query()->create(['business_id' => $biz, 'company_id' => $biz, 'name' => 'Haldi Soap', 'sku' => 'SOAP', 'status' => 'active']);
        $this->actingAs($user)->withSession(['business_id' => $biz]);

        $this->postJson('/app/inventory/opening-stock', ['branch_id' => $branch, 'warehouse_id' => $wh, 'opening_date' => date('Y-m-d'), 'status' => 'posted',
            'items' => [['product_id' => $dal->id, 'quantity' => 5, 'purchase_cost' => 50], ['product_id' => $soap->id, 'quantity' => 5, 'purchase_cost' => 50]]])->assertCreated();

        $res = $this->postJson('/app/sales/invoices', [
            'branch_id' => $branch, 'warehouse_id' => $wh, 'invoice_date' => date('Y-m-d'), 'sale_type' => 'cash',
            'invoice_type' => 'retail_invoice', 'tax_type' => 'intrastate', 'status' => 'approved',
            'items' => [
                ['product_id' => $dal->id, 'quantity' => 1, 'selling_rate' => 100, 'gst_rate' => 5],
                ['product_id' => $soap->id, 'quantity' => 1, 'selling_rate' => 100, 'gst_rate' => 18],
            ],
        ]);
        $res->assertCreated();

        $rates = DB::table('sales_items')->orderBy('id')->pluck('gst_rate')->map(fn ($r) => (float) $r)->all();
        $this->assertSame([5.0, 18.0], $rates);

        $ret = app(GstReturnService::class)->build($biz, date('Y-m-01'), date('Y-m-t'));
        $this->assertSame([], $ret['gstr1']['odd_rates']);
        $this->assertEqualsCanonicalizing([5.0, 18.0], collect($ret['gstr1']['hsn'])->pluck('rate')->all());
        // The portal file also needs HSN split by buyer type, the document series and credit notes.
        $json = app(GstReturnService::class)->gstr1Json($ret);
        $this->assertCount(2, $json['hsn']['hsn_b2c']);
        $this->assertArrayNotHasKey('hsn_b2b', $json['hsn']);
        $this->assertSame(1, $json['doc_issue']['doc_det'][0]['doc_num']);
        $this->assertSame(1, $json['doc_issue']['doc_det'][0]['docs'][0]['totnum']);
        $this->assertSame('INV-2026-00001', $json['doc_issue']['doc_det'][0]['docs'][0]['from']);

        $cust = DB::table('customers')->insertGetId(['business_id' => $biz, 'company_id' => $biz, 'name' => 'Reg Buyer', 'customer_name' => 'Reg Buyer', 'gstin' => '05BBBBB1111B1Z5', 'created_at' => now(), 'updated_at' => now()]);
        $rid = DB::table('sales_return_vouchers')->insertGetId(['business_id' => $biz, 'branch_id' => $branch, 'warehouse_id' => $wh, 'customer_id' => $cust, 'voucher_number' => 'SRT-1', 'credit_note_number' => 'CN-0001',
            'return_date' => date('Y-m-d'), 'taxable_amount' => 100, 'cgst_amount' => 9, 'sgst_amount' => 9, 'grand_total' => 118, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sales_return_items')->insert(['sales_return_voucher_id' => $rid, 'sales_item_id' => DB::table('sales_items')->value('id'), 'product_id' => $soap->id, 'product_name_snapshot' => 'Haldi Soap', 'quantity' => 1, 'selling_rate' => 100, 'taxable_amount' => 100, 'gst_rate' => 18, 'cgst_amount' => 9, 'sgst_amount' => 9, 'line_total' => 118, 'created_at' => now(), 'updated_at' => now()]);
        $json = app(GstReturnService::class)->gstr1Json(app(GstReturnService::class)->build($biz, date('Y-m-01'), date('Y-m-t')));
        $this->assertSame('05BBBBB1111B1Z5', $json['cdnr'][0]['ctin']);
        $this->assertSame('CN-0001', $json['cdnr'][0]['nt'][0]['nt_num']);
        $this->assertSame(18.0, (float) $json['cdnr'][0]['nt'][0]['itms'][0]['itm_det']['rt']);
        $this->assertSame(5, collect($json['doc_issue']['doc_det'])->last()['doc_num']);
    }

    public function test_document_series_handles_financial_year_suffix_and_gaps(): void
    {
        $biz = DB::table('companies')->insertGetId(['name' => 'Doc Co', 'created_at' => now(), 'updated_at' => now()]);
        $branch = DB::table('branches')->insertGetId(['business_id' => $biz, 'name' => 'Main', 'code' => 'MAIN', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $wh = DB::table('warehouses')->insertGetId(['business_id' => $biz, 'branch_id' => $branch, 'name' => 'Store', 'code' => 'ST', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $svc = app(GstReturnService::class);
        $m = new \ReflectionMethod($svc, 'documentSeries');
        $m->setAccessible(true);
        foreach (['PTL/H/079/26-27', 'PTL/H/080/26-27', 'PTL/H/082/26-27', 'PTL/H/090/26-27'] as $n) {
            DB::table('sales_vouchers')->insert(['business_id' => $biz, 'branch_id' => $branch, 'warehouse_id' => $wh, 'invoice_number' => $n, 'voucher_number' => 'V' . $n, 'invoice_date' => '2026-08-05', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        }
        $docs = $m->invoke($svc, $biz, '2026-08-01', '2026-08-31');
        $row = $docs[0]['docs'];
        $this->assertCount(1, $row);
        $this->assertSame(['from' => 'PTL/H/079/26-27', 'to' => 'PTL/H/090/26-27', 'totnum' => 12, 'cancel' => 8, 'net_issue' => 4], $row[0]);
    }

    public function test_cgst_and_sgst_always_add_up_to_the_line_gst(): void
    {
        $calc = app(\App\Services\SalesCalculationService::class);
        // 265 at 5% = 13.25: half is 6.625, which cannot be split into two equal paise amounts.
        $line = $calc->calculateLineTax(['quantity' => 1, 'selling_rate' => 265, 'gst_rate' => 5], 'intrastate');
        $this->assertEqualsWithDelta(13.25, $line['cgst_amount'] + $line['sgst_amount'], 0.0001);
        $this->assertEqualsWithDelta(278.25, $line['line_total'], 0.0001);
    }
}
