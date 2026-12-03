<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Product;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class ScanBarcodeTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    public function test_a_scanned_barcode_or_the_sku_printed_on_a_label_finds_the_product_of_this_company_only(): void
    {
        // The live database is MySQL, which has FIND_IN_SET; the test database is SQLite.
        DB::connection()->getPdo()->sqliteCreateFunction('FIND_IN_SET', fn ($needle, $list) => (int) in_array((string) $needle, explode(',', (string) $list), true), 2);
        $business = DB::table('companies')->insertGetId(['name' => 'Shop']);
        $other = DB::table('companies')->insertGetId(['name' => 'Other']);
        $this->actingAs($this->createAccessibleUser($business))->withSession(['business_id' => $business]);
        $branch = Branch::query()->forceCreate(['business_id' => $business, 'name' => 'Main', 'code' => 'M', 'status' => 'active']);
        $warehouse = Warehouse::query()->forceCreate(['business_id' => $business, 'branch_id' => $branch->id, 'name' => 'Store', 'code' => 'W', 'status' => 'active']);
        $make = fn (int $company, array $values) => Product::query()->create(array_merge(['business_id' => $company, 'company_id' => $company, 'name' => 'Item', 'unit' => 'PCS', 'product_type' => 'service', 'item_type' => 'non_stock', 'status' => 'active'], $values));

        $noBarcode = $make($business, ['sku' => 'ITM-00001']);
        // Another product whose barcode is the same text as that SKU: the barcode wins.
        $make($business, ['sku' => 'ITM-00002', 'barcode' => null]);
        $byBarcode = $make($business, ['sku' => 'X-1', 'barcode' => 'ITM-00002']);
        $make($other, ['sku' => 'FOREIGN']);

        $scan = fn (string $code) => $this->getJson('/app/sales/invoices/products/scan?'.http_build_query(['barcode' => $code, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id]));

        $scan('ITM-00001')->assertOk()->assertJsonFragment(['id' => $noBarcode->id]);
        $scan('ITM-00002')->assertOk()->assertJsonFragment(['id' => $byBarcode->id]);
        $scan('FOREIGN')->assertStatus(422);
        $scan('NOTHING')->assertStatus(422);
    }
}
