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
    }
}
