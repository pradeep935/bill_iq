<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class SalesInvoiceProfitTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    public function test_each_bill_and_today_show_profit_to_those_who_may_see_reports_only(): void
    {
        $business = DB::table('companies')->insertGetId(['name' => 'Profit Co', 'created_at' => now(), 'updated_at' => now()]);
        $branch = DB::table('branches')->insertGetId(['business_id' => $business, 'name' => 'Main', 'code' => 'MAIN', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $warehouse = DB::table('warehouses')->insertGetId(['business_id' => $business, 'branch_id' => $branch, 'name' => 'Store', 'code' => 'ST', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $owner = $this->createAccessibleUser($business, ['role_id' => 2]);
        $staff = $this->createAccessibleUser($business, ['role_id' => 3]);

        $product = \App\Models\Product::query()->create(['business_id' => $business, 'company_id' => $business, 'name' => 'Item', 'sku' => 'ITEM', 'product_type' => 'goods', 'item_type' => 'stock', 'track_inventory' => true, 'tracking_type' => 'none', 'gst_rate' => 5, 'status' => 'active'])->id;
        $bill = function (string $number, float $taxable, float $cost, float $qty, float $free = 0, string $status = 'approved') use ($business, $branch, $warehouse, $product) {
            $id = DB::table('sales_vouchers')->insertGetId([
                'business_id' => $business, 'branch_id' => $branch, 'warehouse_id' => $warehouse, 'voucher_number' => $number, 'invoice_number' => $number,
                'invoice_date' => now()->toDateString(), 'sale_type' => 'cash', 'invoice_type' => 'retail_invoice', 'tax_type' => 'intrastate', 'status' => $status,
                'taxable_amount' => $taxable, 'grand_total' => $taxable * 1.05, 'paid_amount' => 0, 'balance_amount' => $taxable * 1.05, 'payment_status' => 'unpaid',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('sales_items')->insert([
                'sales_voucher_id' => $id, 'product_id' => $product, 'product_name_snapshot' => 'Item', 'sku_snapshot' => 'I', 'quantity' => $qty, 'free_quantity' => $free,
                'selling_rate' => 10, 'discount_amount' => 0, 'taxable_amount' => $taxable, 'gst_rate' => 5, 'line_total' => $taxable * 1.05, 'cost_rate' => $cost,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return $id;
        };
        $bill('B-1', 1000, 6.5, 100);          // 1000 - 650 = 350
        $bill('B-2', 200, 12, 10, 2);          // 200 - 12 x (10 + 2 free) = 56
        $bill('B-3', 50, 60, 1);               // sold below cost: 50 - 60 = -10

        $rows = collect($this->actingAs($owner)->getJson('/app/sales/invoices/list')->assertOk()->json('sales'))->keyBy('invoice_number');
        $this->assertSame(350.0, (float) $rows['B-1']['profit']);
        $this->assertSame(56.0, (float) $rows['B-2']['profit']);
        $this->assertSame(-10.0, (float) $rows['B-3']['profit']);
        $reports = $this->actingAs($owner)->getJson('/app/sales/invoices/reports')->assertOk()->json();
        $this->assertTrue($reports['can_see_profit']);
        $this->assertSame(396.0, (float) $reports['today_profit']);

        // A draft is not counted in today's profit.
        $bill('B-4', 500, 1, 10, 0, 'draft');
        $this->assertSame(396.0, (float) $this->actingAs($owner)->getJson('/app/sales/invoices/reports')->json('today_profit'));

        // Billing staff never see what the goods cost.
        $rows = collect($this->actingAs($staff)->getJson('/app/sales/invoices/list')->assertOk()->json('sales'));
        $this->assertTrue($rows->every(fn ($row) => $row['profit'] === null));
        $reports = $this->actingAs($staff)->getJson('/app/sales/invoices/reports')->assertOk()->json();
        $this->assertFalse($reports['can_see_profit']);
        $this->assertNull($reports['today_profit']);
    }
}
