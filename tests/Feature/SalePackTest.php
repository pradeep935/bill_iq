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

    public function test_six_fixed_packs_survive_save_and_reload_with_shared_sizes(): void
    {
        $pack = static fn ($quantity, $label, $price, $mrp, $cost) => [
            'quantity' => $quantity, 'label' => $label, 'rate' => null,
            'mrp' => $mrp, 'pack_price' => $price, 'pack_cost' => $cost,
        ];
        $rows = [
            $pack(0.25, '250ML(REFILL)', 105.0, 160.0, 66.25),
            $pack(0.5, '500ML(REFILL)', 195.0, 280.0, 132.5),
            $pack(1.0, '1LTR(REFILL)', 380.0, 550.0, 265.0),
            $pack(0.25, '250ML', 120.0, 160.0, 66.25),
            $pack(0.5, '500ML', 225.0, 280.0, 132.5),
            $pack(1.0, '1LTR', 420.0, 550.0, 265.0),
        ];

        $saved = json_encode(SalePacks::clean($rows), JSON_THROW_ON_ERROR);
        $this->assertSame([$rows[0], $rows[3], $rows[1], $rows[4], $rows[2], $rows[5]], SalePacks::clean($saved));

        $company = DB::table('companies')->insertGetId(['name' => 'Pack test', 'created_at' => now(), 'updated_at' => now()]);
        $user = $this->createAccessibleUser($company, ['role_id' => 1]);
        $this->grantCompanyAccess($user, $company, 'owner');
        $this->actingAs($user)->withSession(['business_id' => $company]);
        $payload = [
            'name' => 'Sesame Oil', 'sku' => 'OIL-6', 'product_type' => 'goods', 'item_type' => 'stock',
            'unit' => 'LTR', 'tracking_type' => 'none', 'status' => 'active', 'cost_price' => 265,
            'taxability' => 'exempt', 'reverse_charge' => 'no', 'selling_price' => 0, 'sale_packs' => $rows,
        ];
        $url = '/app/inventory/products';
        $id = $this->postJson("$url/save", $payload)->assertCreated()->json('product.id');
        $payload['id'] = $id;
        $payload['sale_packs'][0]['pack_price'] = 107;
        $payload['sale_packs'][0]['packing_cost'] = 8.5;
        $this->postJson("$url/save", $payload)->assertSuccessful();
        $this->getJson("$url/$id")->assertOk()->assertJsonCount(6, 'product.sale_packs')
            ->assertJsonPath('product.sale_packs.0.pack_price', 107)
            ->assertJsonPath('product.sale_packs.1.pack_price', 120)
            ->assertJsonPath('product.sale_packs.0.packing_cost', 8.5)
            ->assertJsonMissingPath('product.sale_packs.1.packing_cost')
            ->assertJsonPath('product.stock_summary.available', 0);
    }

    public function test_billing_search_gives_the_packing_rates_of_a_product(): void
    {
        $businessId = DB::table('companies')->insertGetId(['name' => 'Bill IQ Test', 'created_at' => now(), 'updated_at' => now()]);
        $user = $this->createAccessibleUser($businessId, ['role_id' => 1]);
        $this->grantCompanyAccess($user, $businessId, 'owner');
        Auth::login($user);
        session(['business_id' => $businessId]);
        Product::query()->create(['business_id' => $businessId, 'company_id' => $businessId, 'name' => 'Sugar Loose', 'sku' => 'SUG-1', 'product_type' => 'goods', 'item_type' => 'stock', 'status' => 'active', 'unit' => 'KG', 'selling_price' => 50,
            'sale_packs' => json_encode([['quantity' => 0.5, 'label' => '500 g', 'rate' => 55, 'pack_cost' => 20, 'packing_cost' => 3]])]);
        Product::query()->create(['business_id' => $businessId, 'company_id' => $businessId, 'name' => 'Sugar Pouch', 'sku' => 'POUCH-1', 'product_type' => 'goods', 'item_type' => 'stock', 'status' => 'active', 'unit' => 'PCS', 'selling_price' => 0, 'is_packing_material' => true]);

        // A packing material is not sold, so it is not a product waiting for its price.
        $this->assertSame(0, app(\App\Services\ProductMasterService::class)->list(['price_missing' => 1])->total());

        $found = app(SalesService::class)->searchProducts('Sugar')->first();

        $this->assertSame([['quantity' => 0.5, 'label' => '500 g', 'rate' => 55.0]], $found['sale_packs']);
        $this->assertEquals(50, $found['selling_rate']);
    }
}
