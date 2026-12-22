<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\SalesVoucher;
use App\Models\StockLedger;
use App\Services\SalesService;
use App\Services\StockService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class PackingManagementTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    private int $business;
    private int $branch;
    private int $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = DB::table('companies')->insertGetId(['name' => 'Packing Co']);
        $user = $this->createAccessibleUser($this->business, ['role_id' => 2, 'status' => 'active', 'is_active' => 1]);
        $this->branch = DB::table('branches')->insertGetId(['business_id' => $this->business, 'name' => 'Main', 'code' => 'MAIN', 'status' => 'active']);
        $this->warehouse = DB::table('warehouses')->insertGetId(['business_id' => $this->business, 'branch_id' => $this->branch, 'name' => 'Main Store', 'code' => 'MAIN', 'status' => 'active']);
        $this->actingAs($user)->withSession(['business_id' => $this->business]);
    }

    public function test_purchase_retail_wholesale_return_and_reversal_share_the_inventory_ledger(): void
    {
        $pouch = $this->material('500g Pouch', 'POUCH');
        $label = $this->material('Label', 'LABEL');
        $almonds = $this->product('Almonds 500g', 'ALM500');
        $this->opening($almonds, 100);
        $this->purchase([$pouch, $label], 100);
        $this->assertSame(100.0, $this->stock($pouch));
        $this->assertSame(100.0, $this->stock($label));

        $this->putJson("/app/inventory/packing/rules/{$almonds->id}", [
            'automatic' => true, 'rules' => [$this->rule($pouch), $this->rule($label)],
        ])->assertOk();
        $this->getJson('/app/sales/invoices/products/search?q=Pouch')->assertOk()->assertJsonMissing(['id' => $pouch->id]);
        $retail = $this->salePayload($almonds, 5);
        $retailId = $this->postJson('/app/sales/invoices', $retail)->assertCreated()->json('sale.id');
        $this->postJson('/app/sales/invoices', $retail)->assertCreated()->assertJsonPath('sale.id', $retailId);
        $this->postJson("/app/sales/invoices/$retailId/post")->assertOk();
        $this->assertSame(95.0, $this->stock($pouch));
        $this->assertSame(95.0, $this->stock($label));

        $customer = DB::table('customers')->insertGetId([
            'business_id' => $this->business, 'company_id' => $this->business, 'name' => 'Wholesale Store',
            'customer_name' => 'Wholesale Store', 'status' => 'active', 'price_type' => 'wholesale',
        ]);
        $wholesale = $this->salePayload($almonds, 50);
        $wholesale['customer_id'] = $customer;
        $wholesale['invoice_type'] = 'tax_invoice';
        $wholesale['items'][0]['selling_rate'] = 8;
        $wholesaleId = $this->postJson('/app/sales/invoices', $wholesale)->assertCreated()->json('sale.id');
        $this->assertSame(45.0, $this->stock($pouch));
        $this->assertSame(45.0, $this->stock($label));

        $invoice = SalesVoucher::query()->findOrFail($wholesaleId);
        app(SalesService::class)->reverse($invoice, 'Cancelled before dispatch');
        $this->assertSame(95.0, $this->stock($pouch));
        $this->assertSame(95.0, $this->stock($label));
        $this->postJson("/app/sales/invoices/$wholesaleId/reverse", ['remarks' => 'Retry reversal'])->assertUnprocessable();
        $this->assertSame(2, StockLedger::query()->where('transaction_type', 'packing_consumption_reversal')->count());
        $this->assertSame(4, StockLedger::query()->where('transaction_type', 'packing_consumption')->count());

        $saleItem = SalesVoucher::findOrFail($retailId)->items()->firstOrFail();
        $this->postJson('/app/sales/returns', [
            'branch_id' => $this->branch, 'warehouse_id' => $this->warehouse, 'sales_voucher_id' => $retailId,
            'customer_id' => SalesVoucher::findOrFail($retailId)->customer_id, 'return_date' => now()->toDateString(),
            'return_type' => 'against_sale', 'tax_type' => 'intrastate', 'settlement_type' => 'customer_credit',
            'reason' => 'Returned after delivery', 'status' => 'approved',
            'items' => [[
                'sales_item_id' => $saleItem->id, 'product_id' => $almonds->id, 'quantity' => 1, 'selling_rate' => 10,
                'gst_rate' => 5, 'return_reason' => 'Returned after delivery', 'condition_status' => 'good', 'restock_status' => 'restock',
            ]],
        ])->assertCreated();
        $this->assertSame(96.0, $this->stock($almonds));
        $this->assertSame(95.0, $this->stock($pouch));
        $this->get('/app/inventory/packing')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Inventory/Packing')->where('summary.materials', 2)
            ->where('materials.data.0.purchased', 100)->where('materials.data.0.consumed', 5)
            ->has('movements.data', 8));
    }

    public function test_history_hides_the_old_version_of_an_edited_purchase_unless_asked(): void
    {
        $pouch = $this->material('Edit Pouch', 'EDITP');
        $supplier = DB::table('suppliers')->insertGetId(['business_id' => $this->business, 'name' => 'Edit Vendor', 'supplier_name' => 'Edit Vendor', 'status' => 'active']);
        $bill = fn (int $quantity) => [
            'branch_id' => $this->branch, 'warehouse_id' => $this->warehouse, 'supplier_id' => $supplier,
            'purchase_date' => now()->toDateString(), 'purchase_type' => 'credit', 'tax_type' => 'intrastate', 'status' => 'approved',
            'items' => [['product_id' => $pouch->id, 'quantity' => $quantity, 'purchase_rate' => 2, 'gst_rate' => 18]],
        ];
        $id = $this->postJson('/app/purchase/bills', $bill(1))->assertCreated()->json('purchase.id');
        $this->putJson("/app/purchase/bills/$id", $bill(1000))->assertOk();

        $this->assertSame(3, StockLedger::query()->where('product_id', $pouch->id)->count());
        $this->assertSame(1000.0, $this->stock($pouch));

        $this->get('/app/inventory/packing')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('movements.data', 1)->where('movements.data.0.quantity', 1000)->where('movements.data.0.type', 'purchase'));
        $this->get('/app/inventory/packing?edits=1')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('movements.data', 3));

        // A purchase that is simply reversed still shows both lines: nothing replaced it.
        $this->postJson("/app/purchase/bills/{$this->postJson('/app/purchase/bills', $bill(5))->assertCreated()->json('purchase.id')}/reverse", ['remarks' => 'Wrong supplier'])->assertOk();
        $this->get('/app/inventory/packing')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('movements.data', 3));
    }

    public function test_variable_sizes_use_the_selected_variant_and_block_invalid_or_short_plans(): void
    {
        $small = $this->material('500g Pouch', 'SMALL');
        $large = $this->material('1kg Pouch', 'LARGE');
        $almonds = $this->product('Loose Almonds', 'ALM', 'KG');
        $variant = $almonds->variantItems()->create(['business_id' => $this->business, 'sku' => 'ALM-RAW']);
        $this->opening($almonds, 10, $variant->id);
        $this->purchase([$small, $large], 3);
        $this->putJson("/app/inventory/packing/rules/{$almonds->id}", [
            'automatic' => true, 'rules' => [
                $this->rule($small, ['product_variant_id' => $variant->id, 'capacity' => 0.5]),
                $this->rule($large, ['product_variant_id' => $variant->id, 'capacity' => 1]),
            ],
        ])->assertOk();

        $sale = $this->salePayload($almonds, 2.5);
        $sale['items'][0]['product_variant_id'] = $variant->id;
        $this->postJson('/app/sales/invoices', $sale)->assertUnprocessable()->assertJsonValidationErrors('items.0.packing_selection');
        $this->assertDatabaseCount('sales_vouchers', 0);
        $sale['items'][0]['packing_selection'] = [
            ['material_id' => $large->id, 'count' => 2], ['material_id' => $small->id, 'count' => 1],
        ];
        $this->postJson('/app/sales/invoices', $sale)->assertCreated();
        $this->assertSame(2.0, $this->stock($small));
        $this->assertSame(1.0, $this->stock($large));

        $sale['submission_key'] = (string) Str::uuid();
        $this->postJson('/app/sales/invoices', $sale)->assertUnprocessable()->assertJsonValidationErrors('packing_stock');
        $this->assertDatabaseCount('sales_vouchers', 1);
        $this->assertSame(2.0, $this->stock($small));
        $this->assertSame(1.0, $this->stock($large));

        $sale['packing_override_reason'] = 'Customer supplied the missing pouch';
        $cashier = $this->createAccessibleUser($this->business, ['role_id' => 3, 'status' => 'active', 'is_active' => 1]);
        $admin = auth()->user();
        $this->actingAs($cashier);
        $this->getJson('/app/inventory/packing/lookup')->assertForbidden();
        $this->postJson('/app/sales/invoices', $sale)->assertUnprocessable()->assertJsonValidationErrors('packing_stock');

        $this->actingAs($admin);
        $this->postJson('/app/sales/invoices', $sale)->assertCreated();
        $this->assertSame(0.0, $this->stock($large));
        $this->assertSame(1.0, $this->stock($small));
    }

    public function test_fixed_pack_rules_use_pack_count_and_held_bills_do_not_consume(): void
    {
        $pouch = $this->material('500g Pouch', 'POUCH');
        $almonds = $this->product('Loose Almonds', 'ALM', 'KG');
        $almonds->update(['sale_packs' => [['quantity' => 0.5, 'pack_price' => 20]]]);
        $this->opening($almonds, 10);
        $this->purchase([$pouch], 10);
        $this->putJson("/app/inventory/packing/rules/{$almonds->id}", [
            'automatic' => true, 'rules' => [$this->rule($pouch, ['pack_factor' => 0.5])],
        ])->assertOk();
        $sale = $this->salePayload($almonds, 1);
        $sale['status'] = 'hold';
        $sale['items'][0]['pack_snapshot'] = ['factor' => 0.5, 'count' => 3, 'price' => 20, 'label' => '500g'];
        $id = $this->postJson('/app/sales/invoices', $sale)->assertCreated()->json('sale.id');
        $this->assertSame(10.0, $this->stock($pouch));
        $complete = array_replace($sale, ['status' => 'approved', 'submission_key' => (string) Str::uuid()]);
        $this->putJson("/app/sales/invoices/$id", $complete)->assertOk()->assertJsonPath('sale.id', $id);
        $this->putJson("/app/sales/invoices/$id", $complete)->assertOk()->assertJsonPath('sale.id', $id);
        $this->assertSame(7.0, $this->stock($pouch));

        $cancelled = $this->postJson('/app/sales/invoices', array_replace($sale, ['submission_key' => (string) Str::uuid()]))
            ->assertCreated()->json('sale.id');
        $this->postJson("/app/sales/invoices/$cancelled/cancel")->assertOk();
        $this->assertSame(7.0, $this->stock($pouch));
    }

    public function test_unlisted_or_incomplete_fixed_pack_cannot_bypass_packing_rules(): void
    {
        $pouch = $this->material('500g Pouch', 'POUCH');
        $goods = $this->product('Almonds', 'ALM', 'KG');
        $goods->update(['sale_packs' => [
            ['quantity' => 0.5, 'pack_price' => 20],
            ['quantity' => 0.25, 'rate' => 40],
        ]]);
        $variant = $goods->variantItems()->create(['business_id' => $this->business, 'sku' => 'ALM-RAW']);
        $this->opening($goods, 10, $variant->id);
        $this->purchase([$pouch], 5);
        $this->putJson("/app/inventory/packing/rules/{$goods->id}", [
            'automatic' => true, 'rules' => [$this->rule($pouch, ['product_variant_id' => $variant->id, 'pack_factor' => 0.5])],
        ])->assertOk();

        $sale = $this->salePayload($goods, 1);
        $sale['items'][0]['product_variant_id'] = $variant->id;
        $sale['items'][0]['pack_snapshot'] = ['factor' => 0.25, 'count' => 4, 'price' => 10, 'label' => '250g'];
        $movements = StockLedger::count();
        $this->postJson('/app/sales/invoices', $sale)->assertUnprocessable()->assertJsonValidationErrors('items.0.pack_snapshot.factor');

        unset($sale['items'][0]['pack_snapshot']['count']);
        $this->postJson('/app/sales/invoices', $sale)->assertUnprocessable()->assertJsonValidationErrors('items.0.pack_snapshot');

        $sale['items'][0]['pack_snapshot'] = ['factor' => 0.5, 'count' => 2, 'price' => 20, 'label' => '500g'];
        $foreignVariant = $this->product('Cashews', 'CASHEW')->variantItems()->create(['business_id' => $this->business, 'sku' => 'CASHEW-RAW']);
        $sale['items'][0]['product_variant_id'] = $foreignVariant->id;
        $this->postJson('/app/sales/invoices', $sale)->assertUnprocessable()->assertJsonValidationErrors('items.0.product_variant_id');
        $this->assertDatabaseCount('sales_vouchers', 0);
        $this->assertSame($movements, StockLedger::count());
        $this->assertSame(5.0, $this->stock($pouch));

        $sale['items'][0]['product_variant_id'] = $variant->id;
        $sale['status'] = 'hold';
        $id = $this->postJson('/app/sales/invoices', $sale)->assertCreated()->json('sale.id');
        $goods->update(['sale_packs' => []]);
        $this->postJson("/app/sales/invoices/$id/post")->assertUnprocessable()->assertJsonValidationErrors('items.0.pack_snapshot.factor');
        $this->assertSame('hold', SalesVoucher::findOrFail($id)->status);
        $this->assertSame($movements, StockLedger::count());
    }

    public function test_draft_return_cannot_restore_stock_after_its_sale_is_reversed(): void
    {
        $pouch = $this->material('Pouch', 'POUCH');
        $goods = $this->product('Almonds', 'ALM');
        $this->opening($goods, 10);
        $this->purchase([$pouch], 5);
        $this->putJson("/app/inventory/packing/rules/{$goods->id}", [
            'automatic' => true, 'rules' => [$this->rule($pouch)],
        ])->assertOk();
        $sale = SalesVoucher::findOrFail($this->postJson('/app/sales/invoices', $this->salePayload($goods, 2))
            ->assertCreated()->json('sale.id'));
        $return = $this->postJson('/app/sales/returns', [
            'branch_id' => $this->branch, 'warehouse_id' => $this->warehouse, 'sales_voucher_id' => $sale->id,
            'customer_id' => $sale->customer_id, 'return_date' => now()->toDateString(),
            'return_type' => 'against_sale', 'tax_type' => 'intrastate', 'settlement_type' => 'customer_credit',
            'reason' => 'Draft return', 'status' => 'draft',
            'items' => [[
                'sales_item_id' => $sale->items()->firstOrFail()->id, 'product_id' => $goods->id, 'quantity' => 1,
                'selling_rate' => 10, 'gst_rate' => 5, 'return_reason' => 'Draft return', 'condition_status' => 'good',
                'restock_status' => 'restock',
            ]],
        ])->assertCreated()->json('return.id');

        app(SalesService::class)->reverse($sale);
        $this->postJson("/app/sales/returns/$return/approve")->assertUnprocessable()->assertJsonValidationErrors('sales_voucher_id');
        $this->assertDatabaseHas('sales_return_vouchers', ['id' => $return, 'status' => 'draft']);
        $this->assertDatabaseMissing('stock_ledgers', ['transaction_type' => 'sales_return', 'reference_id' => $return]);
        $this->assertSame(10.0, $this->stock($goods));
        $this->assertSame(5.0, $this->stock($pouch));
    }

    public function test_override_posting_rolls_back_if_required_audit_insert_fails(): void
    {
        $pouch = $this->material('Pouch', 'POUCH');
        $label = $this->material('Label', 'LABEL');
        $goods = $this->product('Almonds', 'ALM');
        $this->opening($goods, 10);
        $this->purchase([$pouch, $label], 3);
        $this->putJson("/app/inventory/packing/rules/{$goods->id}", [
            'automatic' => true, 'rules' => [$this->rule($pouch), $this->rule($label, ['quantity' => 2])],
        ])->assertOk();
        $sale = $this->salePayload($goods, 2);
        $sale['packing_override_reason'] = 'Customer provided one label';
        $movements = StockLedger::count();

        DB::unprepared('CREATE TEMP TABLE audit_failure (enabled INTEGER NOT NULL)');
        DB::table('audit_failure')->insert(['enabled' => 1]);
        DB::unprepared("CREATE TEMP TRIGGER reject_override_audit BEFORE INSERT ON audit_logs
            WHEN NEW.summary LIKE '%Override: Customer provided one label' AND (SELECT enabled FROM audit_failure) = 1
            BEGIN SELECT RAISE(ABORT, 'Override audit write failed'); END");

        $this->withoutExceptionHandling();
        try {
            $this->postJson('/app/sales/invoices', $sale);
            $this->fail('Posting succeeded without the override audit record.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('Override audit write failed', $exception->getMessage());
        } finally {
            DB::table('audit_failure')->update(['enabled' => 0]);
        }

        $this->assertDatabaseCount('sales_vouchers', 0);
        $this->assertSame($movements, StockLedger::count());
        $this->assertSame(3.0, $this->stock($pouch));
        $this->assertSame(3.0, $this->stock($label));
        $this->assertSame(10.0, $this->stock($goods));

        $voucher = $this->postJson('/app/sales/invoices', $sale)->assertCreated()->json('sale');
        $audit = \App\Models\AuditLog::query()->where('record_id', $voucher['id'])->where('summary', 'like', '%Override:%')->firstOrFail();
        $this->assertSame(auth()->id(), (int) $audit->changed_by_user_id);
        $this->assertEquals([
            'invoice_number' => $voucher['invoice_number'], 'packing_material_id' => $label->id, 'packing_material' => 'Label',
            'requested_quantity' => 4, 'issued_quantity' => 3, 'packing_override_reason' => 'Customer provided one label',
        ], collect($audit->changes)->pluck('new_value', 'field_name')->all());
    }

    private function material(string $name, string $sku): Product
    {
        $response = $this->postJson('/app/inventory/products', [
            'name' => $name, 'sku' => $sku, 'unit' => 'PCS', 'is_packing_material' => true,
            'packing_size' => '500 g', 'item_type' => 'stock', 'product_type' => 'goods',
            'tracking_type' => 'none', 'taxability' => 'exempt', 'reverse_charge' => 'no', 'cost_price' => 2, 'selling_price' => 0,
            'reorder_stock' => 1, 'status' => 'active',
        ])->assertCreated()->assertJsonPath('product.is_packing_material', true)->assertJsonPath('product.selling_price', 0);

        return Product::findOrFail($response->json('product.id'));
    }

    private function product(string $name, string $sku, string $unit = 'PCS'): Product
    {
        return Product::create([
            'business_id' => $this->business, 'company_id' => $this->business, 'name' => $name, 'sku' => $sku,
            'unit' => $unit, 'product_type' => 'goods', 'item_type' => 'stock', 'track_inventory' => true,
            'tracking_type' => 'none', 'status' => 'active', 'selling_price' => 10,
        ]);
    }

    private function rule(Product $material, array $extra = []): array
    {
        return $extra + ['material_id' => $material->id, 'quantity' => 1, 'enabled' => true];
    }

    private function salePayload(Product $product, float $quantity): array
    {
        return [
            'branch_id' => $this->branch, 'warehouse_id' => $this->warehouse, 'invoice_date' => now()->toDateString(),
            'sale_type' => 'cash', 'invoice_type' => 'retail_invoice', 'tax_type' => 'intrastate', 'status' => 'approved',
            'submission_key' => (string) Str::uuid(),
            'items' => [['product_id' => $product->id, 'quantity' => $quantity, 'selling_rate' => 10, 'gst_rate' => 5]],
        ];
    }

    private function purchase(array $products, int $quantity): void
    {
        $supplier = DB::table('suppliers')->insertGetId(['business_id' => $this->business, 'name' => 'Packing Vendor', 'supplier_name' => 'Packing Vendor', 'status' => 'active']);
        $this->postJson('/app/purchase/bills', [
            'branch_id' => $this->branch, 'warehouse_id' => $this->warehouse, 'supplier_id' => $supplier,
            'purchase_date' => now()->toDateString(), 'purchase_type' => 'credit', 'tax_type' => 'intrastate', 'status' => 'approved',
            'items' => array_map(fn (Product $product) => ['product_id' => $product->id, 'quantity' => $quantity, 'purchase_rate' => 2, 'gst_rate' => 18], $products),
        ])->assertCreated();
        $this->assertDatabaseHas('purchase_items', ['product_id' => $products[0]->id, 'purchase_rate' => 2, 'gst_rate' => 18]);
    }

    private function opening(Product $product, float $quantity, ?int $variant = null): void
    {
        app(StockService::class)->increaseStock($this->scope($product) + [
            'transaction_type' => 'opening_stock', 'reference_type' => Product::class, 'reference_id' => $product->id,
            'quantity' => $quantity, 'unit_cost' => 5, 'product_variant_id' => $variant,
        ]);
    }

    private function stock(Product $product): float
    {
        return app(StockService::class)->getCurrentStock($this->scope($product));
    }

    private function scope(Product $product): array
    {
        return ['business_id' => $this->business, 'branch_id' => $this->branch, 'warehouse_id' => $this->warehouse, 'product_id' => $product->id];
    }
}
