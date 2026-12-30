<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class ChallanPackTest extends TestCase
{
    use InteractsWithCompanyAccess, RefreshDatabase;

    private int $branch;
    private int $warehouse;
    private int $customer;
    private Product $honey;

    protected function setUp(): void
    {
        parent::setUp();
        $stamp = ['created_at' => now(), 'updated_at' => now()];
        $business = DB::table('companies')->insertGetId(['name' => 'Shop'] + $stamp);
        $this->actingAs($this->createAccessibleUser($business))->withSession(['business_id' => $business]);
        $this->branch = DB::table('branches')->insertGetId(['business_id' => $business, 'name' => 'Main', 'code' => 'M', 'status' => 'active'] + $stamp);
        $this->warehouse = DB::table('warehouses')->insertGetId(['business_id' => $business, 'branch_id' => $this->branch, 'name' => 'Store', 'code' => 'W', 'status' => 'active'] + $stamp);
        $this->customer = DB::table('customers')->insertGetId(['business_id' => $business, 'company_id' => $business, 'name' => 'Asha', 'customer_name' => 'Asha', 'customer_type' => 'retail', 'status' => 'active'] + $stamp);
        $this->honey = Product::query()->create(['business_id' => $business, 'company_id' => $business, 'name' => 'Honey', 'sku' => 'H1', 'unit' => 'KG', 'product_type' => 'goods', 'item_type' => 'stock', 'track_inventory' => true,
            'tracking_type' => 'none', 'status' => 'active', 'selling_price' => 700, 'gst_rate' => 5, 'tax_inclusive' => true, 'sale_packs' => json_encode([
                ['quantity' => 0.5, 'label' => '500GM', 'pack_price' => 360, 'mrp' => 550, 'pack_cost' => 224], ['quantity' => 0.5, 'label' => '500GM(REFILL)', 'pack_price' => 345, 'mrp' => 550, 'pack_cost' => 224]])]);
        StockLedger::query()->create(['business_id' => $business, 'branch_id' => $this->branch, 'warehouse_id' => $this->warehouse, 'product_id' => $this->honey->id, 'transaction_type' => 'opening_stock',
            'reference_type' => Product::class, 'reference_id' => $this->honey->id, 'quantity_in' => 10, 'quantity_out' => 0, 'unit_cost' => 448, 'stock_value' => 4480]);
    }

    public function test_packs_leave_stock_by_weight_and_are_billed_at_the_pack_price(): void
    {
        // The quantity the screen sends is the pack count; the server works out the weight.
        $id = $this->send(['dispatch_quantity' => 3, 'pack' => ['quantity' => 0.5, 'label' => '500GM(REFILL)', 'count' => 3]])->assertCreated()->json('delivery_challan.id');
        $this->assertSame(8.5, $this->stock());
        $line = DB::table('delivery_challan_items')->where('delivery_challan_id', $id)->first();
        $this->assertSame([1.5, '500GM(REFILL)', 3], [(float) $line->dispatch_quantity, json_decode($line->package_snapshot)->label, json_decode($line->package_snapshot)->count]);

        $sale = $this->postJson("/app/sales/delivery-challans/$id/invoice")->assertSuccessful()->json('sale.id');
        $this->assertSame(1035.0, (float) DB::table('sales_vouchers')->where('id', $sale)->value('grand_total'));
        $this->assertSame(1.5, (float) DB::table('sales_items')->where('sales_voucher_id', $sale)->value('quantity'));
        $this->assertSame(8.5, $this->stock());
    }

    public function test_a_draft_keeps_its_packs_and_loose_goods_work_as_before(): void
    {
        $id = $this->send(['dispatch_quantity' => 2, 'pack' => ['quantity' => 0.5, 'label' => '500GM', 'count' => 2]], 'draft')->assertCreated()->json('delivery_challan.id');
        $this->assertSame(10.0, $this->stock());
        $this->postJson("/app/sales/delivery-challans/$id/dispatch")->assertOk();
        $this->assertSame(9.0, $this->stock());
        $loose = $this->send(['dispatch_quantity' => 1.25])->assertCreated()->json('delivery_challan.id');
        $this->assertSame(7.75, $this->stock());
        $sale = $this->postJson("/app/sales/delivery-challans/$loose/invoice")->assertSuccessful()->json('sale.id');
        $this->assertSame(875.0, (float) DB::table('sales_vouchers')->where('id', $sale)->value('grand_total'));
    }

    public function test_an_unknown_pack_or_too_many_packs_change_nothing(): void
    {
        $this->send(['dispatch_quantity' => 1, 'pack' => ['quantity' => 0.25, 'label' => '250GM', 'count' => 1]])->assertUnprocessable()->assertJsonValidationErrors('items.0.pack');
        $this->send(['dispatch_quantity' => 1, 'pack' => ['quantity' => 0.5, 'label' => '500GM', 'count' => 1.5]])->assertUnprocessable();
        $this->assertFalse($this->send(['dispatch_quantity' => 21, 'pack' => ['quantity' => 0.5, 'label' => '500GM', 'count' => 21]])->isSuccessful());
        $this->assertSame([10.0, 0], [$this->stock(), DB::table('delivery_challans')->count()]);
    }

    public function test_a_pack_removed_after_sending_is_billed_by_weight_and_costs_stay_private(): void
    {
        $id = $this->send(['dispatch_quantity' => 2, 'pack' => ['quantity' => 0.5, 'label' => '500GM', 'count' => 2]])->assertCreated()->json('delivery_challan.id');
        $refs = $this->getJson('/app/sales/order-management/references')->assertOk();
        $this->assertSame('500GM', $refs->json('products.0.sale_packs.0.label'));
        $this->assertArrayNotHasKey('pack_cost', $refs->json('products.0.sale_packs.0'));
        $this->honey->update(['sale_packs' => null]);
        $sale = $this->postJson("/app/sales/delivery-challans/$id/invoice")->assertSuccessful()->json('sale.id');
        $this->assertSame(700.0, (float) DB::table('sales_vouchers')->where('id', $sale)->value('grand_total'));
    }

    public function test_the_item_detail_typed_on_a_challan_is_printed_on_the_bill(): void
    {
        $id = $this->send(['dispatch_quantity' => 1, 'remarks' => 'Jar of 500GM, wrapped'])->assertCreated()->json('delivery_challan.id');
        $this->assertSame('Jar of 500GM, wrapped', DB::table('delivery_challan_items')->where('delivery_challan_id', $id)->value('remarks'));
        $sale = $this->postJson("/app/sales/delivery-challans/$id/invoice")->assertSuccessful()->json('sale.id');
        $this->assertSame('Jar of 500GM, wrapped', DB::table('sales_items')->where('sales_voucher_id', $sale)->value('remarks'));
    }

    public function test_a_sent_challan_can_be_changed_and_only_the_difference_moves(): void
    {
        $id = $this->send(['dispatch_quantity' => 3, 'pack' => ['quantity' => 0.5, 'label' => '500GM', 'count' => 3]])->assertCreated()->json('delivery_challan.id');
        $this->assertSame(8.5, $this->stock());
        // A draft status sent for a challan that has gone out does not undo it.
        $this->edit($id, [['dispatch_quantity' => 1, 'pack' => ['quantity' => 0.5, 'label' => '500GM(REFILL)', 'count' => 1]], ['dispatch_quantity' => 2.25]], 'draft')->assertOk()->assertJsonPath('delivery_challan.status', 'dispatched');
        $this->assertSame(7.25, $this->stock());
        $this->assertSame(1, DB::table('delivery_challans')->count());
        $this->assertSame(448.0, $this->averageCost());

        // More than there is: nothing changes.
        $this->assertFalse($this->edit($id, [['dispatch_quantity' => 11]])->isSuccessful());
        $this->assertSame([7.25, 2], [$this->stock(), DB::table('delivery_challan_items')->count()]);
        // The challan's own goods count as available: all 10 may go.
        $this->edit($id, [['dispatch_quantity' => 10]])->assertOk();
        $this->assertSame(0.0, $this->stock());

        $this->postJson("/app/sales/delivery-challans/$id/invoice")->assertSuccessful();
        $this->edit($id, [['dispatch_quantity' => 1]])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame(0.0, $this->stock());
    }

    public function test_a_draft_challan_is_changed_without_touching_stock_and_can_then_be_sent(): void
    {
        $id = $this->send(['dispatch_quantity' => 1], 'draft')->assertCreated()->json('delivery_challan.id');
        $this->edit($id, [['dispatch_quantity' => 2]], 'draft')->assertOk();
        $this->assertSame(10.0, $this->stock());
        $this->edit($id, [['dispatch_quantity' => 2]])->assertOk();
        $this->assertSame(8.0, $this->stock());
        $other = DB::table('companies')->insertGetId(['name' => 'Other', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('delivery_challans')->where('id', $id)->update(['business_id' => $other]);
        $this->edit($id, [['dispatch_quantity' => 1]])->assertNotFound();
    }

    public function test_billing_a_challan_keeps_the_average_cost_so_profit_is_right(): void
    {
        $id = $this->send(['dispatch_quantity' => 5, 'unit_cost' => 0])->assertCreated()->json('delivery_challan.id');
        $sale = $this->postJson("/app/sales/delivery-challans/$id/invoice")->assertSuccessful()->json('sale.id');
        app(\App\Services\SalesService::class)->post(\App\Models\SalesVoucher::query()->findOrFail($sale));
        $this->assertSame([5.0, 448.0], [$this->stock(), $this->averageCost()]);
    }

    public function test_challans_are_found_by_number_customer_and_item(): void
    {
        $this->send(['dispatch_quantity' => 1])->assertCreated();
        foreach (['DC-' . date('Y') . '-00001' => 1, 'asha' => 1, 'Honey' => 1, 'DC-' . date('Y') . '-00009' => 0] as $q => $count) {
            $rows = $this->getJson('/app/sales/delivery-challans/list?q=' . $q)->assertOk()->assertJsonCount($count, 'delivery_challans');
        }
        $this->assertSame(now()->toDateString(), $this->getJson('/app/sales/delivery-challans/list')->json('delivery_challans.0.challan_date'));
        $this->getJson('/app/search?q=DC-' . date('Y'))->assertOk()->assertJsonFragment(['label' => 'Delivery Challans']);
    }

    private function edit(int $id, array $items, string $status = 'dispatched')
    {
        return $this->putJson("/app/sales/delivery-challans/$id", ['branch_id' => $this->branch, 'warehouse_id' => $this->warehouse, 'customer_id' => $this->customer, 'challan_date' => now()->toDateString(),
            'status' => $status, 'items' => array_map(fn ($item) => ['product_id' => $this->honey->id] + $item, $items)]);
    }

    private function averageCost(): float
    {
        return app(\App\Services\StockService::class)->getAverageCost(['business_id' => $this->honey->business_id, 'product_id' => $this->honey->id]);
    }

    private function send(array $item, string $status = 'dispatched')
    {
        return $this->postJson('/app/sales/delivery-challans', ['branch_id' => $this->branch, 'warehouse_id' => $this->warehouse, 'customer_id' => $this->customer, 'challan_date' => now()->toDateString(),
            'status' => $status, 'items' => [['product_id' => $this->honey->id] + $item]]);
    }

    private function stock(): float
    {
        return (float) DB::table('stock_ledgers')->where('product_id', $this->honey->id)->selectRaw('SUM(quantity_in - quantity_out) as q')->value('q');
    }
}
