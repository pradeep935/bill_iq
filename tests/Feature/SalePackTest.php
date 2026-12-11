<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Services\SalesService;
use App\Support\SalePacks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class SalePackTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    protected function beforeRefreshingDatabase(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts));
        }
    }

    public function test_packing_rows_are_cleaned_and_sorted(): void
    {
        $this->assertSame([
            ['quantity' => 0.1, 'label' => '100 g', 'rate' => 58.0],
            ['quantity' => 0.5, 'label' => '', 'rate' => 55.0],
            ['quantity' => 1.0, 'label' => '', 'rate' => null],
        ], SalePacks::clean([
            ['quantity' => '1', 'rate' => ''],
            ['quantity' => '0.5', 'rate' => '55'],
            ['quantity' => '', 'rate' => '99'],
            ['quantity' => 0.1, 'label' => ' 100 g ', 'rate' => 58],
        ]));
        $this->assertSame([], SalePacks::clean(null));
    }

    public function test_billing_search_gives_the_packing_rates_of_a_product(): void
    {
        $businessId = DB::table('companies')->insertGetId(['name' => 'Bill IQ Test', 'created_at' => now(), 'updated_at' => now()]);
        $user = $this->createAccessibleUser($businessId, ['role_id' => 1]);
        $this->grantCompanyAccess($user, $businessId, 'owner');
        Auth::login($user);
        session(['business_id' => $businessId]);
        Product::query()->create(['business_id' => $businessId, 'company_id' => $businessId, 'name' => 'Sugar Loose', 'sku' => 'SUG-1', 'product_type' => 'goods', 'item_type' => 'stock', 'status' => 'active', 'unit' => 'KG', 'selling_price' => 50,
            'sale_packs' => json_encode([['quantity' => 0.5, 'label' => '500 g', 'rate' => 55, 'pack_cost' => 20]])]);
        Product::query()->create(['business_id' => $businessId, 'company_id' => $businessId, 'name' => 'Sugar Pouch', 'sku' => 'POUCH-1', 'product_type' => 'goods', 'item_type' => 'stock', 'status' => 'active', 'unit' => 'PCS', 'selling_price' => 0, 'is_packing_material' => true]);

        // A packing material is not sold, so it is not a product waiting for its price.
        $this->assertSame(0, app(\App\Services\ProductMasterService::class)->list(['price_missing' => 1])->total());

        $found = app(SalesService::class)->searchProducts('Sugar')->first();

        $this->assertSame([['quantity' => 0.5, 'label' => '500 g', 'rate' => 55.0]], $found['sale_packs']);
        $this->assertEquals(50, $found['selling_rate']);
    }
}
