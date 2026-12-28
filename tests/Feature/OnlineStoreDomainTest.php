<?php

namespace Tests\Feature;

use App\Models\CompanyFeature;
use App\Models\OnlineProduct;
use App\Models\OnlineStore;
use App\Models\Product;
use App\Models\StockLedger;
use App\Models\User;
use App\Support\StoreDomains;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

/** A shop on its own web address, next to the normal /store/name link. */
class OnlineStoreDomainTest extends TestCase
{
    use InteractsWithCompanyAccess, RefreshDatabase;

    private int $business;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://app.billiq.test']);
        Cache::flush();
        $this->business = $this->shop('Hari Store', 'hari-store', 'www.harishop.in');
        $product = Product::query()->create(['business_id' => $this->business, 'company_id' => $this->business, 'name' => 'Red Rice', 'sku' => 'RICE', 'product_type' => 'goods', 'item_type' => 'stock',
            'track_inventory' => true, 'tracking_type' => 'none', 'gst_rate' => 0, 'status' => 'active', 'selling_price' => 100, 'unit' => 'KG']);
        $branch = DB::table('branches')->where('business_id', $this->business)->value('id');
        $warehouse = DB::table('warehouses')->where('business_id', $this->business)->value('id');
        StockLedger::query()->create(['business_id' => $this->business, 'branch_id' => $branch, 'warehouse_id' => $warehouse, 'product_id' => $product->id, 'transaction_type' => 'opening_stock',
            'reference_type' => Product::class, 'reference_id' => $product->id, 'quantity_in' => 10, 'quantity_out' => 0, 'unit_cost' => 10, 'stock_value' => 100]);
        OnlineProduct::query()->create(['business_id' => $this->business, 'product_id' => $product->id, 'is_visible' => true]);
        $this->admin = User::factory()->create(['role_id' => 1, 'is_active' => 1, 'status' => 'active']);
    }

    public function test_the_shop_opens_on_its_own_address_and_the_bill_iq_app_does_not(): void
    {
        $home = $this->get('https://harishop.in/')->assertOk()->assertSee('Red Rice');
        $home->assertSee('href="https://harishop.in/products"', false);
        $home->assertSee('<link rel="canonical" href="https://harishop.in">', false);
        $this->assertStringNotContainsString('/store/hari-store', $home->getContent(), 'links on the shop\'s address are clean');
        // "www" and the bare name are the same shop.
        $this->get('https://www.harishop.in/products')->assertOk()->assertSee('Red Rice');
        $this->get('https://harishop.in/cart')->assertOk()->assertSee('Your cart');
        $this->get('https://harishop.in/sitemap.xml')->assertOk()->assertSee('<loc>https://harishop.in/products</loc>', false);
        // A product page must open, not redirect to itself.
        $id = \App\Models\Product::query()->where('name', 'Red Rice')->value('id');
        $this->get('https://harishop.in/p/' . $id . '-red-rice')->assertOk()->assertSee('Red Rice');
        // Bill IQ's login and app are not there.
        $this->get('https://harishop.in/login')->assertNotFound();
        $this->get('https://harishop.in/app/sales/invoices')->assertNotFound();
    }

    public function test_the_normal_link_keeps_working_and_tells_search_engines_about_the_own_address(): void
    {
        $page = $this->get('https://app.billiq.test/store/hari-store')->assertOk()->assertSee('Red Rice');
        $this->assertMatchesRegularExpression('#href="https?://[^"/]+/store/hari-store/products"#', $page->getContent(), 'the normal link keeps its own navigation');
        $page->assertSee('<link rel="canonical" href="https://harishop.in">', false);
        $this->get('https://app.billiq.test/store/hari-store/products')->assertOk();
        $this->get('https://app.billiq.test/login')->assertOk();
    }

    public function test_an_order_can_be_placed_on_the_own_address(): void
    {
        $product = Product::query()->where('sku', 'RICE')->first();
        $this->post('https://harishop.in/cart', ['product_id' => $product->id, 'option' => 'u', 'count' => 2, 'add' => 1])->assertRedirect('https://harishop.in/cart');
        $this->get('https://harishop.in/cart')->assertOk()->assertSee('₹200.00');
    }

    public function test_an_address_nobody_has_goes_to_the_app_as_before(): void
    {
        $this->get('https://random-site.example/login')->assertOk();
        $this->get('https://random-site.example/store/hari-store')->assertOk();
    }

    public function test_a_shop_that_is_switched_off_or_expired_is_not_served_on_its_address(): void
    {
        CompanyFeature::query()->where('business_id', $this->business)->update(['enabled' => false]);
        Cache::flush();
        $this->get('https://harishop.in/')->assertOk(); // no store here: Bill IQ's own start page
        $this->assertNull(StoreDomains::slugFor('harishop.in'));

        CompanyFeature::query()->where('business_id', $this->business)->update(['enabled' => true, 'expires_on' => now()->subDay()]);
        Cache::flush();
        $this->assertNull(StoreDomains::slugFor('harishop.in'));
    }

    public function test_the_super_admin_sets_cleans_and_protects_the_address(): void
    {
        $url = "/app/platform/companies/{$this->business}/online-store";
        $grant = ['enabled' => true, 'expires_on' => null, 'products' => null, 'themes' => ['fresh']];
        $this->actingAs($this->admin);

        $this->put($url, $grant + ['domain' => 'HTTPS://WWW.NewShop.in/products?x=1'])->assertRedirect();
        $this->assertSame('newshop.in', CompanyFeature::query()->where('business_id', $this->business)->first()->limits['domain']);
        $this->assertSame('hari-store', StoreDomains::slugFor('newshop.in'));
        $this->assertNull(StoreDomains::slugFor('harishop.in'), 'the old address stops working at once');

        $this->put($url, $grant + ['domain' => 'not an address'])->assertSessionHasErrors('domain');
        $this->put($url, $grant + ['domain' => 'app.billiq.test'])->assertSessionHasErrors('domain');
        $this->put($url, $grant + ['domain' => 'billiq.test'])->assertSessionHasErrors('domain');

        $other = DB::table('companies')->insertGetId(['name' => 'Other', 'created_at' => now(), 'updated_at' => now()]);
        $this->put("/app/platform/companies/$other/online-store", $grant + ['domain' => 'www.newshop.in'])->assertSessionHasErrors('domain');
        $this->assertDatabaseMissing('company_features', ['business_id' => $other]);

        $this->put($url, $grant + ['domain' => ''])->assertRedirect();
        $this->assertNull(StoreDomains::slugFor('newshop.in'));
        $this->assertMatchesRegularExpression('#<link rel="canonical" href="https?://[^"/]+/store/hari-store">#', $this->get('https://app.billiq.test/store/hari-store')->assertOk()->getContent());
    }

    public function test_only_the_super_admin_can_set_an_address(): void
    {
        $owner = $this->createAccessibleUser($this->business);
        $this->actingAs($owner)->putJson("/app/platform/companies/{$this->business}/online-store", ['enabled' => true, 'themes' => ['fresh'], 'domain' => 'mine.in'])->assertForbidden();
        $this->assertSame('harishop.in', CompanyFeature::query()->where('business_id', $this->business)->first()->limits['domain']);
    }

    public function test_addresses_are_written_one_way(): void
    {
        $this->assertSame('shop.co.in', StoreDomains::normalize(' https://www.Shop.co.in/abc '));
        $this->assertSame('shop.in', StoreDomains::normalize('SHOP.in.'));
        $this->assertNull(StoreDomains::normalize('localhost'));
        $this->assertNull(StoreDomains::normalize('a b.com'));
        $this->assertNull(StoreDomains::normalize(''));
    }

    private function shop(string $name, string $slug, string $domain): int
    {
        $business = DB::table('companies')->insertGetId(['name' => $name, 'state' => 'Uttarakhand', 'created_at' => now(), 'updated_at' => now()]);
        $branch = DB::table('branches')->insertGetId(['business_id' => $business, 'name' => 'Main', 'code' => 'MAIN', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $warehouse = DB::table('warehouses')->insertGetId(['business_id' => $business, 'branch_id' => $branch, 'name' => 'Store', 'code' => 'ST', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('company_features')->insert(['business_id' => $business, 'feature' => 'online_store', 'enabled' => true, 'limits' => json_encode(['domain' => StoreDomains::normalize($domain)])]);
        OnlineStore::query()->create(['business_id' => $business, 'branch_id' => $branch, 'warehouse_id' => $warehouse, 'slug' => $slug, 'name' => $name, 'is_published' => true, 'delivery_charge' => 0]);

        return $business;
    }
}
