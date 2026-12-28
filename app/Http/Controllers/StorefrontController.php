<?php

namespace App\Http\Controllers;

use App\Models\OnlineOrder;
use App\Models\OnlineStore;
use App\Services\CompanyFeatures;
use App\Services\OnlineOrderService;
use App\Services\StorefrontService;
use App\Support\QrCode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The public pages of a company's online store. Made on the server so search engines and WhatsApp can read them. */
class StorefrontController extends Controller
{
    private const PER_PAGE = 24;

    public function __construct(private StorefrontService $storefront) {}

    public function home(string $slug)
    {
        return $this->page($slug, function (OnlineStore $store) {
            $theme = $this->storefront->theme($store);
            $top = $this->storefront->products($store)->orderByDesc('online_products.is_featured')->orderByDesc('online_products.id')->limit(8)->get();
            $offers = array_diff($this->storefront->offers($store)['ids'], $top->pluck('id')->all());
            $onOffer = $offers ? $this->storefront->products($store)->whereIn('products.id', $offers)->orderByDesc('online_products.id')->limit(4)->get() : [];

            return $this->view($store, 'home', ['cards' => $this->storefront->cards($store, $top), 'offerCards' => $this->storefront->cards($store, $onOffer),
                'categoryImages' => $this->storefront->categoryImages($store), 'offerImage' => StorefrontService::imageUrl($store->offer_path), 'title' => $store->seo_title ?: $store->name,
                'description' => $store->seo_description ?: ($store->tagline ?: "Shop online from {$store->name}."), 'canonical' => $store->publicLink(),
                'schema' => array_filter(['@context' => 'https://schema.org', '@type' => 'Store', 'name' => $store->name, 'url' => $store->publicLink(), 'telephone' => $store->phone,
                    'address' => $store->address, 'image' => StorefrontService::imageUrl($store->banner_path ?: $store->logo_path)])]);
        });
    }

    public function products(Request $request, string $slug, ?string $category = null)
    {
        return $this->page($slug, function (OnlineStore $store) use ($request, $category) {
            $search = trim(Str::limit((string) $request->query('q', ''), 80, ''));
            $sort = in_array($request->query('sort'), ['new', 'name'], true) ? $request->query('sort') : 'featured';
            $current = $category ? $this->storefront->categories($store)->firstWhere('id', (int) $category) : null;
            abort_if($category && !$current, 404);

            $onOffer = !$current && $request->boolean('offers');
            $query = $this->storefront->products($store)
                ->when($onOffer, fn ($q) => $q->whereIn('products.id', $this->storefront->offers($store)['ids']))
                ->when($current, fn ($q) => $q->where('products.category_id', $current->id))
                ->when($search !== '', function ($q) use ($search) {
                    // Every word must be there, in any order.
                    foreach (array_slice(preg_split('/\s+/', $search), 0, 6) as $word) {
                        $q->where(fn ($w) => $w->where('products.name', 'like', '%' . addcslashes($word, '%_\\') . '%')->orWhere('products.brand', 'like', '%' . addcslashes($word, '%_\\') . '%'));
                    }
                });
            match ($sort) {
                'name' => $query->orderBy('products.name'),
                'new' => $query->orderByDesc('online_products.id'),
                default => $query->orderByDesc('online_products.is_featured')->orderBy('products.name'),
            };
            $page = $query->orderBy('products.id')->paginate(self::PER_PAGE)->withQueryString();
            $link = $store->publicLink($current ? 'c/' . $current->id . '-' . StorefrontService::slug($current->name) : 'products');
            $heading = $current->name ?? ($onOffer ? 'Offers' : 'All products');

            return $this->view($store, 'products', ['page' => $page, 'cards' => $this->storefront->cards($store, $page->items()), 'heading' => $heading,
                'current' => $current, 'search' => $search, 'sort' => $sort, 'onOffer' => $onOffer, 'title' => "$heading | {$store->name}",
                'description' => "Buy {$heading} online from {$store->name}.", 'canonical' => $link . ($page->currentPage() > 1 ? '?page=' . $page->currentPage() : ''),
                // Search results are endless combinations; only real lists belong in a search engine.
                'noindex' => $search !== '' || $onOffer || $page->isEmpty()]);
        });
    }

    public function product(string $slug, string $id)
    {
        return $this->page($slug, function (OnlineStore $store) use ($id) {
            $product = $this->storefront->products($store)->where('products.id', (int) $id)->firstOrFail();
            $card = $this->storefront->card($store, $product);
            abort_if($card['options'] === [], 404);
            if ($store->currentLink() !== $card['url']) {
                return redirect($card['url'], 301);
            }
            $more = $this->storefront->products($store)->where('products.id', '!=', $product->id)
                ->when($product->category_id, fn ($q) => $q->where('products.category_id', $product->category_id))->orderByDesc('online_products.is_featured')->limit(4)->get();
            $about = $card['description'] ?: "Buy {$card['name']} online from {$store->name}.";

            return $this->view($store, 'product', ['card' => $card, 'more' => $this->storefront->cards($store, $more),
                'title' => $card['seo_title'] ?: "{$card['name']} | {$store->name}", 'description' => $card['seo_description'] ?: Str::limit($about, 157),
                'canonical' => $store->publicLink('p/' . $card['id'] . '-' . StorefrontService::slug($card['name'])), 'shareImage' => $card['image'], 'schema' => $this->productSchema($card)]);
        });
    }

    public function info(string $slug, string $topic)
    {
        return $this->page($slug, function (OnlineStore $store) use ($topic) {
            $text = $topic === 'about' ? $store->about : $store->policy;
            abort_if(trim((string) $text) === '', 404);
            $heading = $topic === 'about' ? 'About us' : 'Delivery and return policy';

            return $this->view($store, 'info', ['heading' => $heading, 'text' => $text, 'title' => "$heading | {$store->name}",
                'description' => Str::limit(preg_replace('/\s+/', ' ', $text), 157), 'canonical' => $store->publicLink($topic)]);
        });
    }

    public function cart(Request $request, string $slug)
    {
        return $this->page($slug, fn (OnlineStore $store) => $this->view($store, 'cart', ['cart' => $this->priced($request, $store),
            'title' => "Cart | {$store->name}", 'noindex' => true]));
    }

    /** Adds to, changes or empties a cart line. */
    public function updateCart(Request $request, string $slug)
    {
        return $this->page($slug, function (OnlineStore $store) use ($request) {
            $data = $request->validate(['product_id' => ['required', 'integer', 'min:1'], 'option' => ['required', 'string', 'max:20'],
                'count' => ['required', 'integer', 'min:0', 'max:' . StorefrontService::MAX_COUNT], 'add' => ['nullable', 'boolean']]);
            $cart = $request->session()->get($this->cartKey($store), []);
            $before = (int) ($cart[$data['product_id']][$data['option']] ?? 0);
            $count = min(StorefrontService::MAX_COUNT, $request->boolean('add') ? $before + $data['count'] : $data['count']);
            unset($cart[$data['product_id']][$data['option']]);
            if ($count > 0 && ($before || count($cart, COUNT_RECURSIVE) < 200)) {
                $cart[$data['product_id']][$data['option']] = $count;
            }
            $request->session()->put($this->cartKey($store), array_filter($cart));
            if ($request->expectsJson()) {
                $priced = $this->priced($request, $store);

                return response()->json(['count' => array_sum(array_column($priced['lines'], 'count')), 'total' => '₹' . number_format($priced['items_total'], 2), 'problem' => $priced['problems'][0] ?? null]);
            }

            return redirect($store->link('cart'));
        });
    }

    public function checkout(Request $request, string $slug)
    {
        return $this->page($slug, function (OnlineStore $store) use ($request) {
            $cart = $this->priced($request, $store);
            if (!$cart['lines'] || $cart['problems']) {
                return redirect($store->link('cart'));
            }

            return $this->view($store, 'checkout', ['cart' => $cart, 'states' => $this->states(), 'payments' => $this->payments($store),
                'submissionKey' => (string) Str::uuid(), 'title' => "Checkout | {$store->name}", 'noindex' => true]);
        });
    }

    public function placeOrder(Request $request, string $slug, OnlineOrderService $orders)
    {
        return $this->page($slug, function (OnlineStore $store) use ($request, $orders) {
            $request->merge(['mobile' => substr(preg_replace('/\D+/', '', (string) $request->input('mobile')), -10)]);
            $states = $this->states();
            $data = $request->validate([
                'customer_name' => ['required', 'string', 'max:120'], 'mobile' => ['required', 'regex:/^[6-9]\d{9}$/'], 'email' => ['nullable', 'email', 'max:255'],
                'address' => ['required', 'string', 'min:8', 'max:500'], 'city' => ['required', 'string', 'max:100'], 'pincode' => ['required', 'regex:/^[1-9]\d{5}$/'],
                'state_id' => [$states->isEmpty() ? 'nullable' : 'required', Rule::in($states->pluck('id'))], 'note' => ['nullable', 'string', 'max:500'],
                'payment_method' => ['required', Rule::in(array_keys($this->payments($store)))], 'submission_key' => ['required', 'uuid'],
                'agreed_total' => ['required', 'numeric'], 'website' => ['prohibited'],
            ], ['mobile.regex' => 'Enter a 10 digit mobile number.', 'pincode.regex' => 'Enter a 6 digit PIN code.', 'state_id.required' => 'Choose your state.']);

            // The button pressed twice, or the page sent again: show the order already made.
            $made = OnlineOrder::query()->where('submission_key', $data['submission_key'])->where('business_id', $store->business_id)->first();
            if ($made) {
                return redirect($store->link('order/' . $made->token));
            }
            $served = $store->pincodeList();
            if ($served && !in_array($data['pincode'], $served, true)) {
                throw ValidationException::withMessages(['pincode' => 'Sorry, we do not deliver to this PIN code yet.']);
            }
            $cart = $this->priced($request, $store);
            if (!$cart['lines'] || $cart['problems']) {
                return redirect($store->link('cart'));
            }
            if (abs($cart['grand_total'] - (float) $data['agreed_total']) > 0.004) {
                throw ValidationException::withMessages(['agreed_total' => 'The price changed while you were here. Please check the new total and place the order again.']);
            }
            $order = $orders->place($store, $data, $cart);
            $request->session()->forget($this->cartKey($store));

            return redirect($store->link('order/' . $order->token));
        });
    }

    public function track(string $slug)
    {
        return $this->page($slug, fn (OnlineStore $store) => $this->view($store, 'track', ['title' => "Track order | {$store->name}", 'noindex' => true]));
    }

    /** The order number alone is easy to guess, so the mobile number must match too. */
    public function findOrder(Request $request, string $slug)
    {
        return $this->page($slug, function (OnlineStore $store) use ($request) {
            $data = $request->validate(['order_number' => ['required', 'string', 'max:30'], 'mobile' => ['required', 'string', 'max:20']]);
            $order = OnlineOrder::query()->where('business_id', $store->business_id)->where('order_number', strtoupper(trim($data['order_number'])))
                ->where('mobile', substr(preg_replace('/\D+/', '', $data['mobile']), -10))->first();
            if (!$order) {
                throw ValidationException::withMessages(['order_number' => 'No order found with this order number and mobile number.']);
            }

            return redirect($store->link('order/' . $order->token));
        });
    }

    /** An order can be opened only with its long random link. */
    public function order(string $slug, string $token)
    {
        $store = $this->store($slug);
        $order = OnlineOrder::query()->where('business_id', $store->business_id)->where('token', $token)->with('items')->firstOrFail();
        $upi = $order->payment_method === 'upi' && !in_array($order->status, ['cancelled', 'delivered'], true) ? $this->upiId($store) : null;
        $link = $upi ? 'upi://pay?' . http_build_query(['pa' => $upi, 'pn' => Str::limit($store->name, 40, ''), 'am' => number_format((float) $order->grand_total, 2, '.', ''),
            'cu' => 'INR', 'tn' => $order->order_number], '', '&', PHP_QUERY_RFC3986) : null;

        return $this->view($store, 'order', ['order' => $order, 'upi' => $upi, 'upiLink' => $link, 'qr' => $link && strlen($link) <= 213 ? QrCode::dataUri($link) : null,
            'title' => "Order {$order->order_number} | {$store->name}", 'noindex' => true]);
    }

    public function sitemap(string $slug)
    {
        return $this->page($slug, function (OnlineStore $store) {
            $links = [$store->publicLink(), $store->publicLink('products')];
            foreach ($this->storefront->categories($store) as $category) {
                $links[] = $store->publicLink('c/' . $category->id . '-' . StorefrontService::slug($category->name));
            }
            foreach ($this->storefront->products($store)->setEagerLoads([])->orderBy('products.id')->limit(40000)->toBase()->get(['products.id', 'products.name']) as $row) {
                $links[] = $store->publicLink('p/' . $row->id . '-' . StorefrontService::slug($row->name));
            }
            $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
                . implode('', array_map(fn ($link) => '<url><loc>' . e($link) . '</loc></url>', $links)) . '</urlset>';

            return response($xml, 200, ['Content-Type' => 'application/xml; charset=utf-8']);
        });
    }

    private function store(string $slug): OnlineStore
    {
        abort_unless(CompanyFeatures::ready(), 404);

        return OnlineStore::query()->where('slug', $slug)->firstOrFail();
    }

    private function page(string $slug, callable $show)
    {
        $store = $this->store($slug);

        return $this->storefront->open($store) ? $show($store) : response()->view('store.closed', ['store' => $store], 503)->header('Retry-After', '86400');
    }

    private function view(OnlineStore $store, string $name, array $data)
    {
        $saved = session($this->cartKey($store), []);

        return view("store.$name", $data + [
            'store' => $store, 'theme' => $this->storefront->theme($store), 'categories' => $this->storefront->categories($store),
            'cartCount' => array_sum(array_map('array_sum', $saved)), 'cartTotal' => $saved ? ($data['cart'] ?? $this->storefront->cart($store, $saved))['items_total'] : 0,
            'bestOffer' => $this->storefront->offers($store)['best'], 'highlights' => $this->storefront->highlights($store), 'current' => null, 'search' => '',
            'logo' => StorefrontService::imageUrl($store->logo_path), 'banner' => StorefrontService::imageUrl($store->banner_path),
            'noindex' => false, 'canonical' => null, 'description' => null, 'shareImage' => null, 'schema' => null,
        ]);
    }

    private function productSchema(array $card): array
    {
        return array_filter(['@context' => 'https://schema.org', '@type' => 'Product', 'name' => $card['name'], 'image' => $card['images'],
            'description' => $card['description'] ?: null, 'sku' => $card['sku'], 'brand' => $card['brand'] ? ['@type' => 'Brand', 'name' => $card['brand']] : null,
            'offers' => array_map(fn (array $option) => ['@type' => 'Offer', 'name' => $option['label'], 'price' => number_format($option['display'], 2, '.', ''),
                'priceCurrency' => 'INR', 'url' => $card['url'], 'availability' => 'https://schema.org/' . ($option['in_stock'] ? 'InStock' : 'OutOfStock')], $card['options'])]);
    }

    private function priced(Request $request, OnlineStore $store): array
    {
        return $this->storefront->cart($store, $request->session()->get($this->cartKey($store), []));
    }

    private function cartKey(OnlineStore $store): string
    {
        return 'store_cart_' . $store->id;
    }

    private function states()
    {
        return Schema::hasTable('states') ? DB::table('states')->orderBy('name')->get(['id', 'name']) : collect();
    }

    private function payments(OnlineStore $store): array
    {
        return ($store->cod_enabled ? ['cod' => 'Cash on delivery'] : []) + ($store->upi_enabled && $this->upiId($store) ? ['upi' => 'UPI (scan and pay)'] : []);
    }

    private function upiId(OnlineStore $store): ?string
    {
        return Schema::hasColumn('companies', 'upi_id') ? (DB::table('companies')->where('id', $store->business_id)->value('upi_id') ?: null) : null;
    }
}
