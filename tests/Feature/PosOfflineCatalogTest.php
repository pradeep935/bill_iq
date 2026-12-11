<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\StockLedger;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class PosOfflineCatalogTest extends TestCase
{
    use InteractsWithCompanyAccess, RefreshDatabase;

    public function test_catalog_is_paginated_scoped_and_minimizes_customer_data(): void
    {
        config(['pos.offline_enabled' => true]);
        $business = DB::table('companies')->insertGetId([
            'name' => 'Shop', 'phone' => '9000000010', 'email' => 'shop@example.test', 'address' => 'Company address',
            'logo_path' => 'images/logos/hari-sivananda-logo.jpg', 'thermal_paper_width' => '58mm',
            'thermal_print_options' => json_encode(['show_tax_breakup' => false]),
            'bank_account_number' => 'private-bank-account', 'upi_id' => 'private-payment-id',
        ]);
        $foreign = DB::table('companies')->insertGetId(['name' => 'Other']);
        $user = $this->createAccessibleUser($business);
        $branch = Branch::query()->create(['business_id' => $business, 'name' => 'Main', 'code' => 'M', 'status' => 'active', 'address' => 'Authorized counter address']);
        $warehouse = Warehouse::query()->create(['business_id' => $business, 'branch_id' => $branch->id, 'name' => 'Store', 'code' => 'W', 'status' => 'active']);
        $otherBranch = Branch::query()->create(['business_id' => $business, 'name' => 'Other branch', 'code' => 'O', 'status' => 'active']);
        $otherWarehouse = Warehouse::query()->create(['business_id' => $business, 'branch_id' => $otherBranch->id, 'name' => 'Other warehouse', 'code' => 'X', 'status' => 'active']);
        $this->actingAs($user)->withSession(['business_id' => $business, 'branch_id' => $branch->id]);
        DB::table('pos_offline_pilots')->insert([
            'business_id' => $business, 'operator_id' => $user->id, 'branch_id' => $branch->id,
            'warehouse_id' => $warehouse->id, 'updated_by' => $user->id, 'enabled' => true,
        ]);

        $make = fn (int $company, string $sku) => Product::query()->create([
            'business_id' => $company, 'company_id' => $company, 'name' => $sku, 'sku' => $sku, 'unit' => 'PCS',
            'product_type' => 'service', 'item_type' => 'non_stock', 'status' => 'active',
            'gst_rate' => 18, 'cess_rate' => 1, 'tax_inclusive' => true, 'extra_barcodes' => 'ALIAS1, ALIAS2',
        ]);
        $first = $make($business, 'LOCAL1');
        $make($foreign, 'FOREIGN');
        $last = $make($business, 'LOCAL2');
        $last->update(['product_type' => 'goods', 'item_type' => 'stock', 'track_inventory' => true]);
        foreach ([[$branch, $warehouse, 5], [$otherBranch, $otherWarehouse, 20]] as [$stockBranch, $stockWarehouse, $quantity]) {
            StockLedger::query()->create([
                'business_id' => $business, 'branch_id' => $stockBranch->id, 'warehouse_id' => $stockWarehouse->id,
                'product_id' => $last->id, 'transaction_type' => 'opening_stock',
                'reference_type' => Product::class, 'reference_id' => $last->id,
                'quantity_in' => $quantity, 'quantity_out' => 0, 'unit_cost' => 1, 'stock_value' => $quantity,
            ]);
        }
        $variant = $first->variantItems()->create(['business_id' => $business, 'sku' => 'VAR1', 'barcode' => 'VARIANT']);
        $first->barcodes()->create([
            'business_id' => $business, 'barcode' => 'MAPPED', 'is_active' => true, 'status' => 'active',
            'product_variant_id' => $variant->id,
        ]);
        Customer::query()->create([
            'business_id' => $business, 'company_id' => $business, 'name' => 'Customer',
            'customer_name' => 'Customer', 'customer_code' => 'C1', 'status' => 'active',
            'email' => 'private@example.test', 'mobile' => '9000000000', 'billing_address' => 'Private address',
        ]);

        $scope = [
            'operator_id' => $user->id, 'business_id' => $business,
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
        ];
        $get = fn (array $params) => $this->getJson('/app/sales/pos/offline-catalog?'.http_build_query($params + $scope));
        $product = $get(['section' => 'products', 'limit' => 1])->assertOk()
            ->assertJsonPath('scope', $scope)->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $first->id)->assertJsonPath('items.0.tax_inclusive', true)
            ->assertJsonPath('items.0.gst_rate', 18)->assertJsonPath('items.0.cess_rate', 1)
            ->assertJsonPath('items.0.stock.0.available_stock', null)
            ->assertJsonPath('items.0.stock.1.product_variant_id', $variant->id)
            ->assertJsonFragment(['barcode' => 'MAPPED', 'product_variant_id' => $variant->id, 'batch_id' => null])
            ->assertJsonFragment(['barcode' => 'ALIAS2'])->assertJsonPath('next_after', $first->id);
        $this->assertStringContainsString('no-store', $product->headers->get('Cache-Control'));
        $get(['section' => 'products', 'after' => $first->id])->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $last->id)->assertJsonPath('items.0.stock.0.available_stock', 5)
            ->assertJsonPath('next_after', null);
        $get(['section' => 'customers'])->assertOk()->assertJsonPath('items.0.customer_name', 'Customer')
            ->assertJsonMissingPath('items.0.email')->assertJsonMissingPath('items.0.mobile')->assertJsonMissingPath('items.0.billing_address');
        $settings = $get(['section' => 'settings'])->assertOk()->assertJsonPath('settings.warehouse.id', $warehouse->id)
            ->assertJsonStructure(['settings' => ['payment_methods', 'thermal_paper_width']])
            ->assertJsonPath('settings.print_profile.address', 'Authorized counter address')
            ->assertJsonPath('settings.print_profile.phone', '9000000010')
            ->assertJsonPath('settings.print_profile.thermal_paper_width', '58mm')
            ->assertJsonPath('settings.print_profile.thermal_print_options.show_tax_breakup', false)
            ->assertJsonMissingPath('settings.print_profile.bank_account_number')
            ->assertJsonMissingPath('settings.print_profile.upi');
        $this->assertStringStartsWith('data:image/jpeg;base64,', $settings->json('settings.print_profile.logo_data'));
        DB::table('companies')->where('id', $business)->update(['logo_path' => 'https://example.test/remote.png']);
        $get(['section' => 'settings'])->assertOk()->assertJsonPath('settings.print_profile.logo_data', '');
        $get(['section' => 'settings', 'operator_id' => $user->id + 1])->assertConflict();
        $get(['section' => 'settings', 'business_id' => $foreign])->assertConflict();
        $get(['section' => 'settings', 'warehouse_id' => $otherWarehouse->id])->assertNotFound();
        $get(['section' => 'settings', 'branch_id' => $otherBranch->id, 'warehouse_id' => $otherWarehouse->id])->assertForbidden();
        $get(['section' => 'products', 'limit' => 101])->assertUnprocessable();
        config(['pos.offline_enabled' => false]);
        $get(['section' => 'status'])->assertNotFound();
    }

    public function test_catalog_requires_a_session(): void
    {
        config(['pos.offline_enabled' => true]);
        $this->getJson('/app/sales/pos/offline-catalog?section=status')->assertUnauthorized();
    }
}
