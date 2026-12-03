<?php

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class SalesOrderSaveTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    public function test_a_sales_order_with_a_gst_rate_on_its_lines_can_be_saved(): void
    {
        $business = DB::table('companies')->insertGetId(['name' => 'Shop']);
        $this->actingAs($this->createAccessibleUser($business))->withSession(['business_id' => $business]);
        $stamp = ['created_at' => now(), 'updated_at' => now()];
        $branch = DB::table('branches')->insertGetId(['business_id' => $business, 'name' => 'Main', 'code' => 'M', 'status' => 'active'] + $stamp);
        $warehouse = DB::table('warehouses')->insertGetId(['business_id' => $business, 'branch_id' => $branch, 'name' => 'Store', 'code' => 'W', 'status' => 'active'] + $stamp);
        $customer = DB::table('customers')->insertGetId(['business_id' => $business, 'company_id' => $business, 'name' => 'Asha', 'customer_name' => 'Asha', 'customer_type' => 'retail', 'status' => 'active'] + $stamp);
        $product = Product::query()->create(['business_id' => $business, 'company_id' => $business, 'name' => 'Masala', 'sku' => 'M1', 'unit' => 'PCS', 'product_type' => 'goods', 'item_type' => 'stock', 'status' => 'active']);

        $this->postJson('/app/sales/orders', [
            'branch_id' => $branch, 'warehouse_id' => $warehouse, 'customer_id' => $customer, 'order_date' => now()->toDateString(), 'order_status' => 'draft',
            'items' => [['product_id' => $product->id, 'ordered_quantity' => 2, 'unit_price' => 100, 'discount_amount' => 0, 'gst_rate' => 5]],
        ])->assertSuccessful();

        $line = DB::table('sales_order_items')->first();
        $this->assertSame(10.0, (float) $line->tax_amount);
        $this->assertSame(['gst_rate' => 5], array_map('intval', json_decode($line->tax_snapshot, true)));
    }
}
