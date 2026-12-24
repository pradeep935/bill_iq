<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Product Master > More > Item History: every purchase and sale of one item with party, rate and amount. */
class ProductHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_history_lists_posted_purchases_and_sales_with_party_rate_and_totals(): void
    {
        $biz = DB::table('companies')->insertGetId(['name' => 'Hill Traders', 'gstin' => '05AAAAA0000A1Z5', 'state' => 'Uttarakhand', 'created_at' => now(), 'updated_at' => now()]);
        $user = User::factory()->create(['role_id' => 1, 'is_active' => 1, 'status' => 'active']);
        $branch = DB::table('branches')->insertGetId(['business_id' => $biz, 'name' => 'Main', 'code' => 'MAIN', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $warehouse = DB::table('warehouses')->insertGetId(['business_id' => $biz, 'branch_id' => $branch, 'name' => 'Store', 'code' => 'ST', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $supplier = DB::table('suppliers')->insertGetId(['business_id' => $biz, 'name' => 'Ashu Saini Ji', 'supplier_name' => 'Ashu Saini Ji', 'status' => 'active']);
        $customer = DB::table('customers')->insertGetId(['business_id' => $biz, 'company_id' => $biz, 'name' => 'Haridwar Mart', 'customer_name' => 'Haridwar Mart',
            'customer_type' => 'business', 'status' => 'active', 'credit_limit' => 10000000, 'created_at' => now(), 'updated_at' => now()]);
        $product = Product::query()->create(['business_id' => $biz, 'company_id' => $biz, 'name' => 'Promise Toothpaste', 'sku' => 'PTP', 'status' => 'active']);
        $other = Product::query()->create(['business_id' => $biz, 'company_id' => $biz, 'name' => 'Other Item', 'sku' => 'OTH', 'status' => 'active']);
        $this->actingAs($user)->withSession(['business_id' => $biz]);

        $this->postJson('/app/inventory/opening-stock', ['branch_id' => $branch, 'warehouse_id' => $warehouse, 'opening_date' => now()->subDays(20)->toDateString(), 'status' => 'posted',
            'items' => [['product_id' => $product->id, 'quantity' => 6, 'purchase_cost' => 25]]])->assertCreated();

        $bill = fn (int $qty, float $rate, string $date) => ['branch_id' => $branch, 'warehouse_id' => $warehouse, 'supplier_id' => $supplier, 'supplier_invoice_number' => 'AS-' . $qty,
            'purchase_date' => $date, 'purchase_type' => 'credit', 'tax_type' => 'intrastate', 'status' => 'approved',
            'items' => [['product_id' => $product->id, 'quantity' => $qty, 'purchase_rate' => $rate, 'gst_rate' => 0], ['product_id' => $other->id, 'quantity' => 5, 'purchase_rate' => 9, 'gst_rate' => 0]]];
        $this->postJson('/app/purchase/bills', $bill(20, 30, now()->subDays(10)->toDateString()))->assertCreated();
        $this->postJson('/app/purchase/bills', $bill(10, 32, now()->subDays(2)->toDateString()))->assertCreated();

        $sale = fn (int $qty, string $status) => $this->postJson('/app/sales/invoices', ['branch_id' => $branch, 'warehouse_id' => $warehouse, 'customer_id' => $customer, 'invoice_date' => now()->subDay()->toDateString(),
            'sale_type' => 'credit', 'invoice_type' => 'retail_invoice', 'tax_type' => 'intrastate', 'status' => $status,
            'items' => [['product_id' => $product->id, 'quantity' => $qty, 'selling_rate' => 45, 'gst_rate' => 0]]])->assertCreated();
        $sale(4, 'approved');
        $sale(7, 'draft'); // a draft is not a sale yet

        $history = $this->getJson("/app/inventory/products/{$product->id}/history")->assertOk();
        $rows = collect($history->json('rows'));

        $this->assertSame(['sale', 'purchase', 'purchase', 'stock'], $rows->pluck('type')->all(), 'newest first; draft left out; other item left out');
        $this->assertSame('Opening Stock', $rows[3]['type_label']);
        $this->assertSame('in', $rows[3]['direction']);
        $this->assertEquals(6, $rows[3]['quantity']);
        $this->assertSame('out', $rows[0]['direction']);
        $this->assertSame('Haridwar Mart', $rows[0]['party']);
        $this->assertEquals(4, $rows[0]['quantity']);
        $this->assertEquals(45, $rows[0]['rate']);
        $this->assertSame('Ashu Saini Ji', $rows[1]['party']);
        $this->assertStringContainsString('(Bill AS-10)', $rows[1]['document']);
        $this->assertEquals(32, $rows[1]['rate']);

        $history->assertJsonPath('totals.purchased_quantity', 30)->assertJsonPath('totals.sold_quantity', 4)
            ->assertJsonPath('totals.other_in_quantity', 6)->assertJsonPath('totals.last_purchase.rate', 32)->assertJsonPath('totals.last_sale.party', 'Haridwar Mart');

        $dated = collect($this->getJson("/app/inventory/products/{$product->id}/history?from=" . now()->subDays(5)->toDateString())->json('rows'));
        $this->assertSame(['sale', 'purchase'], $dated->pluck('type')->all());
    }

    public function test_another_business_cannot_read_the_history(): void
    {
        $mine = DB::table('companies')->insertGetId(['name' => 'Mine', 'created_at' => now(), 'updated_at' => now()]);
        $theirs = DB::table('companies')->insertGetId(['name' => 'Theirs', 'created_at' => now(), 'updated_at' => now()]);
        $product = Product::query()->create(['business_id' => $theirs, 'company_id' => $theirs, 'name' => 'Secret', 'sku' => 'SEC', 'status' => 'active']);
        $user = User::factory()->create(['role_id' => 1, 'is_active' => 1, 'status' => 'active']);

        $this->actingAs($user)->withSession(['business_id' => $mine])->getJson("/app/inventory/products/{$product->id}/history")->assertNotFound();
    }
}
