<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Support\PackPurchase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class PackPurchaseTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    public function test_a_product_bought_in_bags_says_how_much_one_bag_holds(): void
    {
        $business = DB::table('companies')->insertGetId(['name' => 'Shop', 'created_at' => now(), 'updated_at' => now()]);
        $bag = DB::table('units')->where('code', 'BAG')->value('id')
            ?: DB::table('units')->insertGetId(['code' => 'BAG', 'name' => 'Bag', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $make = fn (array $values) => Product::query()->create(array_merge(['business_id' => $business, 'company_id' => $business, 'name' => 'Sugar', 'sku' => uniqid('S'), 'product_type' => 'goods', 'item_type' => 'stock', 'status' => 'active'], $values));

        $sugar = $make(['secondary_unit_id' => $bag, 'conversion_factor' => 50]);
        $this->assertSame(['code' => 'BAG', 'name' => 'Bag', 'size' => 50.0], PackPurchase::of($sugar->fresh()));
        $this->assertNull(PackPurchase::of($make([])->fresh()));
        $this->assertNull(PackPurchase::of($make(['secondary_unit_id' => $bag, 'conversion_factor' => 1])->fresh()));

        $this->assertSame([$sugar->id], array_keys(PackPurchase::forBusiness($business)));
        $this->assertSame([], PackPurchase::forBusiness($business + 99));
        foreach ([2 => 200, 5 => 200, 4 => 403] as $role => $status) {
            $user = $this->createAccessibleUser($business, ['role_id' => $role]);
            $this->actingAs($user)->getJson('/app/purchase/packs')->assertStatus($status);
        }
    }
}
