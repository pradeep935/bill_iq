<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class PackBarcodeScanTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    public function test_a_packet_label_leads_to_its_product_and_packet(): void
    {
        // The scan query uses a MySQL function that the test database lacks.
        DB::connection()->getPdo()->sqliteCreateFunction('FIND_IN_SET', fn ($value, $list) => in_array((string) $value, explode(',', (string) $list), true) ? 1 : 0, 2);
        $business = DB::table('companies')->insertGetId(['name' => 'Pack Test']);
        $this->actingAs($this->createAccessibleUser($business))->withSession(['business_id' => $business]);
        $branch = DB::table('branches')->insertGetId(['business_id' => $business, 'name' => 'Main', 'code' => 'M', 'status' => 'active']);
        $warehouse = DB::table('warehouses')->insertGetId(['business_id' => $business, 'branch_id' => $branch, 'name' => 'Store', 'code' => 'S', 'status' => 'active']);
        $product = DB::table('products')->insertGetId([
            'business_id' => $business, 'company_id' => $business, 'name' => 'MOTH', 'sku' => 'MOTH-1', 'status' => 'active', 'allow_negative_stock' => true,
            'sale_packs' => json_encode([['quantity' => 0.5, 'label' => '500GM', 'pack_price' => 85, 'mrp' => 110]]),
        ]);
        $code = '21'.str_pad($product, 6, '0', STR_PAD_LEFT).'000500';
        $scan = fn (string $barcode, int $packs = 1) => $this->getJson('/app/sales/invoices/products/scan?'.http_build_query([
            'barcode' => $barcode, 'branch_id' => $branch, 'warehouse_id' => $warehouse, 'packs' => $packs,
        ]));

        $scan($code)->assertOk()->assertJsonPath('id', $product)->assertJsonPath('scanned_pack', 0.5);
        // The product's own code is still the product, with no packet chosen.
        $scan('MOTH-1')->assertOk()->assertJsonPath('id', $product)->assertJsonMissingPath('scanned_pack');
        // A packet size the product does not sell, and screens that cannot add packets.
        $scan(substr($code, 0, 8).'002000')->assertStatus(422);
        $scan($code, 0)->assertStatus(422);
    }
}
