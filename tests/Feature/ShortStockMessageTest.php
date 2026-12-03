<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class ShortStockMessageTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    public function test_a_short_stock_error_names_the_item_and_the_quantities(): void
    {
        $business = DB::table('companies')->insertGetId(['name' => 'Shop']);
        $this->actingAs($this->createAccessibleUser($business))->withSession(['business_id' => $business]);
        $product = Product::query()->create(['business_id' => $business, 'company_id' => $business, 'name' => 'Khapli Atta 500gm', 'sku' => 'KA', 'unit' => 'PCS', 'product_type' => 'goods', 'item_type' => 'stock', 'status' => 'active']);
        $scope = ['business_id' => $business, 'product_id' => $product->id];

        foreach (['validateAvailableStock', 'validateAvailableToSell'] as $check) {
            try {
                app(StockService::class)->{$check}($scope, 2);
                $this->fail('Selling without stock was allowed.');
            } catch (ValidationException $e) {
                $this->assertStringStartsWith('Not enough stock of Khapli Atta 500gm: 0 available, 2 needed.', $e->errors()['quantity'][0]);
            }
        }
    }
}
