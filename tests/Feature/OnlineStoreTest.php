<?php

namespace Tests\Feature;

use App\Models\OnlineOrder;
use App\Models\OnlineProduct;
use App\Models\OnlineStore;
use App\Models\Product;
use App\Models\SalesVoucher;
use App\Models\StockLedger;
use App\Models\User;
use App\Services\OrderManagementService;
use App\Services\StockService;
use App\Services\StorefrontService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class OnlineStoreTest extends TestCase
{
    use InteractsWithCompanyAccess, RefreshDatabase;

    private int $business;
    private int $branch;
    private int $warehouse;
    private User $owner;
    private OnlineStore $store;
    private Product $rice;
    private Product $pencil;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->business, $this->branch, $this->warehouse, $this->owner, $this->store] = $this->shop('Hari Store', 'hari-store');
        $this->rice = $this->product('Red Rice', ['unit' => 'KG', 'selling_price' => 120, 'online_price' => 100, 'cost_price' => 61.37, 'gst_rate' => 5, 'tax_inclusive' => false, 'mrp' => 130], 10);
        $this->pencil = $this->product('Seed Pencil', ['unit' => 'NOS', 'selling_price' => 90, 'gst_rate' => 18, 'tax_inclusive' => true,
            'sale_packs' => json_encode([['quantity' => 0.1, 'label' => '1 Pencil', 'pack_price' => 10]])], 26);
    }

    public function test_an_order_goes_from_the_store_to_a_bill_with_one_stock(): void
    {
        $this->addToCart($this->rice, 'u', 2);
        $this->addToCart($this->pencil, $this->key($this->pencil, '1 Pencil'), 3);
        // Rice 2 x 100 + 5% = 210, pencils 3 x 10 = 30, delivery 40.
        $this->get('/store/hari-store/cart')->assertOk()->assertSee('₹210.00')->assertSee('₹30.00')->assertSee('₹280.00');
        $page = $this->get('/store/hari-store/checkout')->assertOk()->assertHeader('content-type', 'text/html; charset=utf-8');
        $page->assertSee('noindex', false);

        $payload = $this->address(280);
        $placed = $this->post('/store/hari-store/checkout', $payload)->assertRedirect();
        $order = OnlineOrder::query()->with('items')->sole();
        $this->assertSame('280.00', $order->grand_total);
        $this->get($placed->headers->get('Location'))->assertOk()->assertSee($order->order_number)->assertSee('Order received');
        // Pressing the button again shows the same order.
        $this->post('/store/hari-store/checkout', $payload)->assertRedirect($placed->headers->get('Location'));
        $this->assertSame(1, OnlineOrder::query()->count());
        $this->assertSame(26.0, $this->available($this->pencil), 'an order nobody accepted holds nothing');

        $this->asOwner();
        $this->act($order, 'bill')->assertStatus(422);
        $this->act($order, 'accept')->assertOk();
        $this->act($order, 'accept')->assertStatus(422);
        $this->assertSame(8.0, $this->available($this->rice));
        $this->assertSame(25.7, $this->available($this->pencil));
        $this->assertSame(26.0, $this->onHand($this->pencil), 'goods are still in the shop');

        $this->act($order, 'bill')->assertOk();
        $sale = SalesVoucher::query()->with(['items', 'customer'])->sole();
        $this->assertSame('approved', $sale->status);
        $this->assertSame('280.00', (string) $sale->grand_total);
        $this->assertSame('40.00', (string) $sale->shipping_amount);
        $this->assertSame('Asha Rawat', $sale->customer->customer_name);
        $this->assertSame($order->order_number, $sale->reference_number);
        $this->assertSame(8.0, $this->onHand($this->rice));
        $this->assertSame(25.7, $this->onHand($this->pencil));
        $this->assertSame(25.7, $this->available($this->pencil), 'billed stock is not held a second time');

        $this->act($order, 'cancel')->assertStatus(422);
        $this->act($order, 'dispatched')->assertOk();
        $this->act($order, 'delivered')->assertOk();
        $this->assertSame('delivered', $order->fresh()->status);
        $this->getJson('/app/online-store/orders')->assertOk()->assertJsonPath('orders.data.0.voucher.invoice_number', $sale->invoice_number)->assertJsonPath('counts.delivered', 1);
    }

    public function test_cancelling_an_accepted_order_gives_the_stock_back(): void
    {
        $order = $this->placed($this->rice, 'u', 4);
        $this->asOwner();
        $this->act($order, 'accept')->assertOk();
        $this->assertSame(6.0, $this->available($this->rice));
        $this->act($order, 'cancel', 'Customer asked')->assertOk();
        $this->assertSame(10.0, $this->available($this->rice));
        $this->assertSame('Customer asked', $order->fresh()->cancel_reason);
    }

    public function test_the_last_pieces_are_promised_to_only_one_order(): void
    {
        $first = $this->placed($this->rice, 'u', 7);
        $second = $this->placed($this->rice, 'u', 7);
        $this->asOwner();
        $this->act($first, 'accept')->assertOk();
        $this->act($second, 'accept')->assertStatus(422)->assertJsonValidationErrors(['order' => 'Not enough stock of Red Rice: 3 available, 7 needed']);
        $this->assertSame('new', $second->fresh()->status);
    }

    public function test_a_sales_order_with_the_same_number_does_not_take_the_online_stock(): void
    {
        $order = $this->placed($this->rice, 'u', 7);
        $this->asOwner();
        $this->act($order, 'accept')->assertOk();
        $customer = DB::table('customers')->insertGetId(['company_id' => $this->business, 'business_id' => $this->business, 'name' => 'Counter', 'customer_name' => 'Counter', 'status' => 'active']);
        $sales = app(OrderManagementService::class)->saveSalesOrder(['branch_id' => $this->branch, 'warehouse_id' => $this->warehouse, 'customer_id' => $customer, 'order_date' => now()->toDateString(),
            'order_status' => 'approved', 'items' => [['product_id' => $this->rice->id, 'ordered_quantity' => 7, 'unit_price' => 100]]]);
        $this->assertSame($order->id, $sales->id, 'the two documents share a number in this test');
        $this->assertSame(3.0, (float) $sales->items->first()->reserved_quantity);
    }

    public function test_batch_goods_are_held_and_billed_from_their_batches(): void
    {
        $oil = $this->product('Mustard Oil', ['unit' => 'LTR', 'selling_price' => 200, 'gst_rate' => 0, 'batch_required' => true, 'tracking_type' => 'batch_expiry'], 0);
        foreach ([[3, 30], [5, 90]] as $i => [$quantity, $days]) {
            $batch = DB::table('product_batches')->insertGetId(['business_id' => $this->business, 'product_id' => $oil->id, 'batch_no' => "B$i", 'batch_number' => "B$i", 'expiry_date' => now()->addDays($days)->toDateString(), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            $this->stock($oil, $quantity, $this->business, $this->branch, $this->warehouse, $batch);
        }
        $order = $this->placed($oil, 'u', 4);
        $this->asOwner();
        $this->act($order, 'accept')->assertOk();
        $this->assertSame([3.0, 1.0], DB::table('stock_reservations')->orderBy('id')->pluck('reserved_quantity')->map(fn ($q) => (float) $q)->all());
        $this->act($order, 'bill')->assertOk();
        $this->assertSame(4.0, $this->onHand($oil));
    }

    public function test_the_visitor_cannot_choose_the_price_and_sees_a_changed_one_first(): void
    {
        $this->addToCart($this->rice, 'u', 1);
        $this->post('/store/hari-store/checkout', $this->address(1))->assertSessionHasErrors('agreed_total');
        $this->rice->update(['online_price' => 110]);
        $this->post('/store/hari-store/checkout', $this->address(145))->assertSessionHasErrors('agreed_total');
        $this->assertSame(0, OnlineOrder::query()->count());
    }

    public function test_checkout_rules_of_the_shop_are_kept(): void
    {
        $this->store->update(['minimum_order' => 500, 'pincodes' => '249401, 249407']);
        $this->addToCart($this->rice, 'u', 1);
        $this->get('/store/hari-store/cart')->assertSee('minimum order');
        $this->post('/store/hari-store/checkout', $this->address(145))->assertRedirect(url('/store/hari-store/cart'));
        $this->store->update(['minimum_order' => 0]);
        $this->post('/store/hari-store/checkout', ['pincode' => '110001'] + $this->address(145))->assertSessionHasErrors('pincode');
        $this->post('/store/hari-store/checkout', ['payment_method' => 'upi'] + $this->address(145))->assertSessionHasErrors('payment_method');
        $this->post('/store/hari-store/checkout', ['website' => 'spam'] + $this->address(145))->assertSessionHasErrors('website');
        $this->addToCart($this->rice, 'u', 50);
        $this->get('/store/hari-store/cart')->assertSee('not in stock');
        $this->get('/store/hari-store/checkout')->assertRedirect(url('/store/hari-store/cart'));
        $this->assertSame(0, OnlineOrder::query()->count());
    }

    public function test_public_pages_show_only_what_the_shop_put_online(): void
    {
        $hidden = $this->product('Secret Item', ['selling_price' => 77], 5, false);
        $this->product('Priceless', ['selling_price' => 0], 5);
        $this->product('Phone', ['selling_price' => 9000, 'serial_required' => true], 5);
        $this->rice->update(['description' => '</script><script>alert(1)</script> Tasty']);

        $home = $this->get('/store/hari-store')->assertOk()->assertSee('Red Rice')->assertDontSee('Secret Item')->assertDontSee('Priceless')->assertDontSee('Phone');
        $home->assertSee('<link rel="canonical" href="' . url('/store/hari-store') . '">', false);
        $this->get('/store/hari-store/products?q=rice+red')->assertOk()->assertSee('Red Rice')->assertDontSee('Seed Pencil')->assertSee('noindex', false);
        $page = $this->get("/store/hari-store/p/{$this->rice->id}-red-rice")->assertOk()->assertSee('₹105.00')->assertDontSee('61.37')->assertDontSee('<script>alert', false);
        $page->assertSee('"@type":"Product"', false)->assertSee('"price":"105.00"', false)->assertSee('og:title', false);
        $this->get("/store/hari-store/p/{$this->rice->id}-old-name")->assertStatus(301)->assertRedirect(url("/store/hari-store/p/{$this->rice->id}-red-rice"));
        $this->get("/store/hari-store/p/{$hidden->id}-secret-item")->assertNotFound();
        $this->get('/store/hari-store/sitemap.xml')->assertOk()->assertSee('red-rice', false)->assertDontSee('secret', false);
        $this->get('/store/nobody')->assertNotFound();
    }

    public function test_two_shops_never_mix(): void
    {
        [$business, $branch, $warehouse, $owner] = $this->shop('Other Shop', 'other-shop');
        $theirs = $this->product('Their Soap', ['selling_price' => 50], 5, true, $business, $branch, $warehouse);
        $order = $this->placed($this->rice, 'u', 1);

        $this->get("/store/hari-store/p/{$theirs->id}-their-soap")->assertNotFound();
        $this->get('/store/other-shop')->assertSee('Their Soap')->assertDontSee('Red Rice');
        $this->get("/store/other-shop/order/{$order->token}")->assertNotFound();
        $this->addToCart($theirs, 'u', 1);
        $this->get('/store/hari-store/cart')->assertDontSee('Their Soap');

        $this->actingAs($owner)->withSession(['business_id' => $business]);
        $this->getJson('/app/online-store/orders')->assertOk()->assertJsonPath('orders.total', 0);
        $this->act($order, 'accept')->assertNotFound();
        $this->postJson('/app/online-store/products', ['ids' => [$this->rice->id], 'visible' => false])->assertOk();
        $this->assertTrue(OnlineProduct::query()->where('product_id', $this->rice->id)->sole()->is_visible);
    }

    public function test_a_company_the_super_admin_never_gave_the_store_has_no_menu_and_no_page(): void
    {
        \Illuminate\Support\Facades\DB::table('company_features')->where('business_id', $this->business)->delete();
        $this->asOwner();
        $this->get('/app/online-store')->assertForbidden();
        $this->postJson('/app/online-store/products', ['ids' => [$this->rice->id], 'visible' => true])->assertForbidden();
        $this->get('/app/dashboard')->assertInertia(fn ($page) => $page->where('features.online_store', false));
        $this->get('/store/hari-store')->assertStatus(503);
    }

    public function test_only_the_super_admin_gives_or_takes_the_store(): void
    {
        $url = "/app/platform/companies/{$this->business}/online-store";
        $grant = ['enabled' => false, 'expires_on' => null, 'products' => 2, 'themes' => ['classic']];
        $this->asOwner();
        $this->putJson($url, $grant)->assertForbidden();

        $admin = User::factory()->create(['role_id' => 1, 'is_active' => 1, 'status' => 'active']);
        $this->actingAs($admin)->withSession(['business_id' => $this->business])->put($url, $grant)->assertRedirect();
        $this->get('/store/hari-store')->assertStatus(503)->assertSee('closed right now');
        $this->asOwner();
        $this->get('/app/online-store')->assertForbidden();

        $this->actingAs($admin)->put($url, ['enabled' => true] + $grant)->assertRedirect();
        $this->get('/store/hari-store')->assertOk()->assertSee('theme-classic', false)->assertSee('Red Rice');
        $this->asOwner();
        $third = $this->product('Third', ['selling_price' => 5], 1, false);
        $this->postJson('/app/online-store/products', ['ids' => [$third->id], 'visible' => true])->assertStatus(422)->assertJsonValidationErrors('ids');
        $this->post('/app/online-store', $this->settings(['theme' => 'fresh']))->assertSessionHasErrors('theme');

        $this->actingAs($admin)->put($url, ['enabled' => true, 'expires_on' => now()->subDay()->toDateString()] + $grant)->assertRedirect();
        $this->get('/store/hari-store')->assertStatus(503);
    }

    public function test_pictures_chosen_before_the_first_save_are_saved_with_the_store_and_can_be_removed(): void
    {
        OnlineStore::query()->where('business_id', $this->business)->delete();
        $this->asOwner();
        $logo = \Illuminate\Http\UploadedFile::fake()->image('my logo.png', 80, 80);
        $this->post('/app/online-store', $this->settings(['logo' => $logo, 'banner' => \Illuminate\Http\UploadedFile::fake()->create('x.php', 5, 'text/plain')]))->assertSessionHasErrors('banner');
        $this->assertSame(0, OnlineStore::query()->where('business_id', $this->business)->count(), 'nothing is saved when a picture is refused');

        $this->post('/app/online-store', $this->settings(['logo' => \Illuminate\Http\UploadedFile::fake()->image('my logo.png', 80, 80)]))->assertSessionHasNoErrors();
        $store = OnlineStore::query()->where('business_id', $this->business)->sole();
        $this->assertMatchesRegularExpression('#^uploads/store_\d+_logo_[a-z0-9]{10}\.png$#', $store->logo_path);
        $this->assertFileExists(public_path($store->logo_path));
        $this->post('/app/online-store/image', ['kind' => 'logo'])->assertSessionHasNoErrors();
        $this->assertNull($store->fresh()->logo_path);
        @unlink(public_path($store->logo_path));
    }

    public function test_the_owner_sets_theme_and_search_text_and_can_close_the_store(): void
    {
        $this->asOwner();
        $this->get('/app/online-store')->assertOk();
        $this->post('/app/online-store', $this->settings(['theme' => 'style', 'primary_color' => '#ffee00', 'seo_title' => 'Organic food in Haridwar']))->assertSessionHasNoErrors();
        $this->get('/store/hari-store')->assertSee('theme-style', false)->assertSee('<title>Organic food in Haridwar</title>', false)->assertSee('--on-brand:#000000', false);
        $this->post('/app/online-store', $this->settings(['primary_color' => 'red;}body{display:none']))->assertSessionHasErrors('primary_color');
        $this->shop('Other', 'taken-link');
        $this->post('/app/online-store', $this->settings(['slug' => 'taken-link']))->assertSessionHasErrors('slug');
        $this->post('/app/online-store', $this->settings(['is_published' => false]))->assertSessionHasNoErrors();
        $this->get('/store/hari-store')->assertStatus(503);

        $this->postJson('/app/online-store/products', ['ids' => [$this->rice->id], 'seo_title' => 'Best red rice'])->assertOk();
        $row = OnlineProduct::query()->where('product_id', $this->rice->id)->sole();
        $this->assertSame(['Best red rice', true], [$row->seo_title, $row->is_visible]);
        $this->getJson('/app/online-store/products?search=rice')->assertOk()->assertJsonPath('products.data.0.options.0.price', 105);
    }

    public function test_every_theme_shows_real_offers_and_the_shops_own_text(): void
    {
        $this->pencil->update(['mrp' => 90]);
        $this->store->update(['about' => 'We grow <b>rice</b>.', 'highlights' => "Easy returns | Within 7 days\n<i>Local</i>", 'offer_text' => 'This week only']);
        foreach (array_keys(OnlineStore::THEMES) as $theme) {
            $this->store->update(['theme' => $theme]);
            // Rice costs 105 against an MRP of 130, which is 19%.
            $this->get('/store/hari-store')->assertOk()->assertSee("theme-$theme", false)->assertSee("assets/storefront/$theme.css", false)->assertSee('19% off')->assertSee('Save up to 19%')
                ->assertSee('Within 7 days')->assertDontSee('<i>Local', false)->assertDontSee('<b>rice', false)->assertSee('Red Rice');
            foreach (['products', 'cart', 'track', 'about', "p/{$this->rice->id}-red-rice"] as $path) {
                $this->get('/store/hari-store/' . $path)->assertOk();
            }
            $this->assertFileExists(public_path("assets/storefront/$theme.css"));
        }
        $this->get('/store/hari-store/products?offers=1')->assertOk()->assertSee("p/{$this->rice->id}-red-rice", false)->assertDontSee("p/{$this->pencil->id}-seed-pencil", false);
    }

    public function test_a_store_without_offers_or_text_promises_nothing_extra(): void
    {
        $this->rice->update(['mrp' => null]);
        $this->get('/store/hari-store')->assertOk()->assertDontSee('% off')->assertDontSee('Save up to')->assertDontSee('return policy')->assertSee('₹40 per order');
    }

    public function test_an_order_is_found_only_with_its_own_mobile_number(): void
    {
        $order = $this->placed($this->rice, 'u', 1);
        $find = fn (string $mobile) => $this->post('/store/hari-store/track', ['order_number' => strtolower($order->order_number), 'mobile' => $mobile]);
        $find('+91 98765 43210')->assertRedirect(url('/store/hari-store/order/' . $order->token));
        $find('9876543219')->assertSessionHasErrors('order_number');
        $this->shop('Other', 'other-shop');
        $this->post('/store/other-shop/track', ['order_number' => $order->order_number, 'mobile' => '9876543210'])->assertSessionHasErrors('order_number');
        $this->postJson('/store/hari-store/cart', ['product_id' => $this->rice->id, 'option' => 'u', 'count' => 2, 'add' => 1])->assertOk()->assertJson(['count' => 2, 'total' => '₹210.00', 'problem' => null]);
    }

    private function shop(string $name, string $slug): array
    {
        $business = DB::table('companies')->insertGetId(['name' => $name, 'state' => 'Uttarakhand', 'created_at' => now(), 'updated_at' => now()]);
        $branch = DB::table('branches')->insertGetId(['business_id' => $business, 'name' => 'Main', 'code' => 'MAIN', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $warehouse = DB::table('warehouses')->insertGetId(['business_id' => $business, 'branch_id' => $branch, 'name' => 'Store', 'code' => 'ST', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('company_features')->insert(['business_id' => $business, 'feature' => 'online_store', 'enabled' => true, 'limits' => '{}']);
        $store = OnlineStore::query()->create(['business_id' => $business, 'branch_id' => $branch, 'warehouse_id' => $warehouse, 'slug' => $slug, 'name' => $name, 'is_published' => true, 'delivery_charge' => 40]);

        return [$business, $branch, $warehouse, $this->createAccessibleUser($business), $store];
    }

    private function product(string $name, array $values, float $stock, bool $online = true, ?int $business = null, ?int $branch = null, ?int $warehouse = null): Product
    {
        $business ??= $this->business;
        $product = Product::query()->create($values + ['business_id' => $business, 'company_id' => $business, 'name' => $name, 'sku' => Str::slug($name), 'product_type' => 'goods', 'item_type' => 'stock',
            'track_inventory' => true, 'tracking_type' => 'none', 'gst_rate' => 0, 'status' => 'active']);
        if ($stock > 0) {
            $this->stock($product, $stock, $business, $branch ?? $this->branch, $warehouse ?? $this->warehouse);
        }
        if ($online) {
            OnlineProduct::query()->create(['business_id' => $business, 'product_id' => $product->id, 'is_visible' => true]);
        }

        return $product;
    }

    private function stock(Product $product, float $quantity, int $business, int $branch, int $warehouse, ?int $batch = null): void
    {
        StockLedger::query()->create(['business_id' => $business, 'branch_id' => $branch, 'warehouse_id' => $warehouse, 'product_id' => $product->id, 'batch_id' => $batch, 'transaction_type' => 'opening_stock',
            'reference_type' => Product::class, 'reference_id' => $product->id, 'quantity_in' => $quantity, 'quantity_out' => 0, 'unit_cost' => 10, 'stock_value' => $quantity * 10]);
    }

    private function key(Product $product, string $label): string
    {
        return collect(app(StorefrontService::class)->options($product))->firstWhere('label', $label)['key'];
    }

    private function addToCart(Product $product, string $option, int $count): void
    {
        $this->post('/store/hari-store/cart', ['product_id' => $product->id, 'option' => $option, 'count' => $count, 'add' => 1])->assertRedirect(url('/store/hari-store/cart'));
    }

    private function placed(Product $product, string $option, int $count): OnlineOrder
    {
        $this->addToCart($product, $option, $count);
        $store = app(StorefrontService::class);
        $total = $store->cart($this->store->fresh(), [$product->id => [$option => $count]])['grand_total'];
        $this->post('/store/hari-store/checkout', $this->address($total))->assertSessionHasNoErrors();

        return OnlineOrder::query()->latest('id')->firstOrFail();
    }

    private function address(float $total): array
    {
        return ['customer_name' => 'Asha Rawat', 'mobile' => '+91 98765 43210', 'address' => '12 Ganga Road, Jwalapur', 'city' => 'Haridwar', 'pincode' => '249407',
            'state_id' => DB::table('states')->where('name', 'Uttarakhand')->value('id') ?: DB::table('states')->value('id'), 'payment_method' => 'cod', 'submission_key' => (string) Str::uuid(), 'agreed_total' => $total];
    }

    private function settings(array $changes = []): array
    {
        return $changes + ['name' => 'Hari Store', 'slug' => 'hari-store', 'is_published' => true, 'branch_id' => $this->branch, 'warehouse_id' => $this->warehouse, 'theme' => 'fresh', 'primary_color' => '#1f7a4d',
            'delivery_charge' => 40, 'minimum_order' => 0, 'cod_enabled' => true, 'upi_enabled' => false];
    }

    private function asOwner(): void
    {
        $this->actingAs($this->owner)->withSession(['business_id' => $this->business]);
    }

    private function act(OnlineOrder $order, string $action, ?string $reason = null)
    {
        return $this->postJson("/app/online-store/orders/{$order->id}", ['action' => $action, 'reason' => $reason]);
    }

    private function available(Product $product): float
    {
        return app(StockService::class)->getAvailableToSell(['business_id' => $this->business, 'branch_id' => $this->branch, 'warehouse_id' => $this->warehouse, 'product_id' => $product->id]);
    }

    private function onHand(Product $product): float
    {
        return round(app(StockService::class)->getCurrentStock(['business_id' => $this->business, 'branch_id' => $this->branch, 'warehouse_id' => $this->warehouse, 'product_id' => $product->id]), 3);
    }
}
