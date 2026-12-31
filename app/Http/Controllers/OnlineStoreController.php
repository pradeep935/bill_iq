<?php

namespace App\Http\Controllers;

use App\Models\CompanyFeature;
use App\Models\OnlineOrder;
use App\Models\OnlineProduct;
use App\Models\OnlineStore;
use App\Services\CompanyFeatures;
use App\Services\OnlineOrderService;
use App\Services\StorefrontService;
use App\Support\StoreDomains;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** The shop owner's side of the online store, and the Super Admin's switch for it. */
class OnlineStoreController extends Controller
{
    public function __construct(private CompanyFeatures $features, private StorefrontService $storefront) {}

    public function index(Request $request)
    {
        $this->guard();
        $businessId = AppController::businessId();
        $store = OnlineStore::query()->where('business_id', $businessId)->first();
        $company = DB::table('companies')->where('id', $businessId)->first();
        $feature = $this->features->get($businessId, CompanyFeatures::ONLINE_STORE);

        return Inertia::render('OnlineStore/Index', [
            'page' => 'online-store', 'title' => 'Online Store', 'initial_tab' => in_array($request->query('tab'), ['orders', 'products', 'settings'], true) ? $request->query('tab') : null,
            'store' => $store ? $store->toArray() + ['link' => $store->link(), 'domain' => $store->domain() ?: null, 'domain_link' => $store->domain() ? $store->publicLink() : null, 'logo_url' => StorefrontService::imageUrl($store->logo_path), 'banner_url' => StorefrontService::imageUrl($store->banner_path), 'offer_url' => StorefrontService::imageUrl($store->offer_path)] : null,
            'defaults' => ['name' => $company->name ?? '', 'slug' => Str::limit(Str::slug($company->name ?? ''), 40, ''), 'phone' => $company->phone ?? '', 'email' => $company->email ?? ''],
            'store_base' => url('/store') . '/',
            // How many products customers can see; an open store with none looks empty, so the screen warns about it.
            'online_products' => $this->visible($businessId)->count(),
            'upi_ready' => !empty($company->upi_id),
            'themes' => collect(OnlineStore::THEMES)->only($feature->limits['themes'] ?? array_keys(OnlineStore::THEMES)),
            'theme_colors' => OnlineStore::THEME_COLORS,
            'product_limit' => $feature->limits['products'] ?? null,
            'expires_on' => $feature->expires_on?->toDateString(),
            'branches' => DB::table('branches')->where('business_id', $businessId)->where('status', 'active')->orderBy('id')->get(['id', 'name']),
            'warehouses' => DB::table('warehouses')->where('business_id', $businessId)->where('status', 'active')->orderBy('id')->get(['id', 'branch_id', 'name']),
        ]);
    }

    public function save(Request $request)
    {
        $this->guard();
        $businessId = AppController::businessId();
        $store = OnlineStore::query()->firstOrNew(['business_id' => $businessId]);
        $themes = $this->features->limit($businessId, CompanyFeatures::ONLINE_STORE, 'themes') ?: array_keys(OnlineStore::THEMES);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['required', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', Rule::unique('online_stores')->ignore($store->id)],
            'is_published' => ['required', 'boolean'],
            'branch_id' => ['required', Rule::exists('branches', 'id')->where('business_id', $businessId)],
            'warehouse_id' => ['required', Rule::exists('warehouses', 'id')->where('business_id', $businessId)->where('branch_id', $request->input('branch_id'))],
            'theme' => ['required', Rule::in($themes)],
            'primary_color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'headline' => ['nullable', 'string', 'max:120'], 'tagline' => ['nullable', 'string', 'max:255'],
            'offer_title' => ['nullable', 'string', 'max:60'], 'offer_text' => ['nullable', 'string', 'max:120'], 'highlights' => ['nullable', 'string', 'max:600'],
            'about' => ['nullable', 'string', 'max:5000'], 'policy' => ['nullable', 'string', 'max:5000'],
            'phone' => ['nullable', 'string', 'max:20'], 'whatsapp' => ['nullable', 'regex:/^[6-9]\d{9}$/'], 'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'], 'fssai' => ['nullable', 'regex:/^\d{14}$/'],
            'delivery_charge' => ['required', 'numeric', 'min:0', 'max:100000'], 'free_delivery_above' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'minimum_order' => ['required', 'numeric', 'min:0', 'max:10000000'], 'pincodes' => ['nullable', 'string', 'max:20000'],
            'cod_enabled' => ['required', 'boolean'], 'upi_enabled' => ['required', 'boolean'],
            'seo_title' => ['nullable', 'string', 'max:70'], 'seo_description' => ['nullable', 'string', 'max:170'],
            'analytics_id' => ['nullable', 'regex:/^G-[A-Z0-9]{4,16}$/'], 'search_console' => ['nullable', 'regex:/^[A-Za-z0-9_-]{10,100}$/'],
            // Pictures chosen before the first save travel with it.
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:3072'], 'banner' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:3072'], 'offer' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:3072'],
        ], ['slug.regex' => 'Use small letters, numbers and single dashes only.', 'slug.unique' => 'Another shop uses this link. Choose a different one.',
            'whatsapp.regex' => 'Enter a 10 digit mobile number.', 'fssai.regex' => 'An FSSAI number has 14 digits.', 'warehouse_id.exists' => 'Choose a warehouse of the selected branch.',
            'analytics_id.regex' => 'It looks like G-XXXXXXXXXX.', 'search_console.regex' => 'Paste only the code inside content="...".']);
        $upi = DB::table('companies')->where('id', $businessId)->value('upi_id');
        if ($data['upi_enabled'] && !$upi) {
            throw ValidationException::withMessages(['upi_enabled' => 'Add your UPI ID in Settings first.']);
        }
        if ($data['is_published'] && !$data['cod_enabled'] && !$data['upi_enabled']) {
            throw ValidationException::withMessages(['cod_enabled' => 'Turn on at least one way to pay before opening the store.']);
        }
        $store->fill(collect($data)->except(['logo', 'banner', 'offer'])->all())->save();
        foreach (['logo', 'banner', 'offer'] as $kind) {
            if ($file = $request->file($kind)) {
                $store->update([$kind . '_path' => $this->keepPicture($store, $kind, $file)]);
            }
        }

        return back()->with('success', 'Online store saved.');
    }

    public function image(Request $request)
    {
        $this->guard();
        $data = $request->validate(['kind' => ['required', Rule::in(['logo', 'banner', 'offer'])], 'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:3072']]);
        $store = OnlineStore::query()->where('business_id', AppController::businessId())->first();
        if (!$store) {
            throw ValidationException::withMessages(['image' => 'Save the store first, then add its pictures.']);
        }
        $file = $request->file('image');
        $store->update([$data['kind'] . '_path' => $file ? $this->keepPicture($store, $data['kind'], $file) : null]);

        return back()->with('success', 'Picture saved.');
    }

    /** The name and ending come from us, never from the uploaded file. */
    private function keepPicture(OnlineStore $store, string $kind, \Illuminate\Http\UploadedFile $file): string
    {
        $name = 'store_' . $store->id . '_' . $kind . '_' . Str::lower(Str::random(10)) . '.' . $file->guessExtension();
        $file->move(public_path('uploads'), $name);

        return 'uploads/' . $name;
    }

    public function products(Request $request)
    {
        $this->guard();
        $businessId = AppController::businessId();
        $filter = $request->query('filter', 'all');
        $search = trim((string) $request->query('search', ''));
        $page = StorefrontService::sellable($businessId)
            ->leftJoin('online_products', 'online_products.product_id', '=', 'products.id')
            ->select('products.*', 'online_products.is_visible', 'online_products.is_featured', 'online_products.seo_title', 'online_products.seo_description')
            ->with('images')
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('products.name', 'like', "%$search%")->orWhere('products.sku', 'like', "%$search%")))
            ->when($filter === 'online', fn ($q) => $q->where('online_products.is_visible', true))
            ->when($filter === 'ready', fn ($q) => StorefrontService::priced($q)->where(fn ($w) => $w->whereNull('online_products.is_visible')->orWhere('online_products.is_visible', false)))
            ->orderByDesc('online_products.is_visible')->orderBy('products.name')->orderBy('products.id')->paginate(25);
        $page->through(fn ($product) => [
            'id' => $product->id, 'name' => $product->name, 'sku' => $product->sku,
            'image' => StorefrontService::imageUrl($product->images->sortByDesc('is_primary')->first()?->image_path),
            'options' => array_map(fn ($option) => ['label' => $option['label'], 'price' => $this->storefront->line($product, $option, 1)['line_total']], $this->storefront->options($product)),
            'has_description' => trim((string) $product->description) !== '',
            'visible' => (bool) $product->is_visible, 'featured' => (bool) $product->is_featured,
            'seo_title' => $product->seo_title, 'seo_description' => $product->seo_description,
        ]);

        return response()->json(['products' => $page, 'online' => $this->visible($businessId)->count()]);
    }

    /** Shows or hides products, or changes one product's search-engine text. */
    public function saveProducts(Request $request)
    {
        $this->guard();
        $businessId = AppController::businessId();
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer', 'distinct'], 'visible' => ['sometimes', 'boolean'], 'featured' => ['sometimes', 'boolean'],
            'seo_title' => ['sometimes', 'nullable', 'string', 'max:70'], 'seo_description' => ['sometimes', 'nullable', 'string', 'max:170']]);

        $saved = DB::transaction(function () use ($data, $businessId) {
            // One company's changes wait for each other, so the product limit holds.
            CompanyFeature::query()->where('business_id', $businessId)->where('feature', CompanyFeatures::ONLINE_STORE)->lockForUpdate()->first();
            $products = StorefrontService::sellable($businessId)->whereIn('products.id', $data['ids'])->get();
            $showing = !empty($data['visible']);
            if ($showing) {
                $products = $products->filter(fn ($product) => $this->storefront->options($product) !== []);
                $limit = $this->features->limit($businessId, CompanyFeatures::ONLINE_STORE, 'products');
                $total = $this->visible($businessId)->whereNotIn('product_id', $products->pluck('id'))->count() + $products->count();
                if ($limit && $total > $limit) {
                    throw ValidationException::withMessages(['ids' => "Your plan allows {$limit} products online. Hide some, or ask for a bigger plan."]);
                }
            }
            $values = collect($data)->only(['seo_title', 'seo_description'])->all()
                + (isset($data['visible']) ? ['is_visible' => $data['visible']] : []) + (isset($data['featured']) ? ['is_featured' => $data['featured']] : []);
            foreach ($products as $product) {
                OnlineProduct::query()->updateOrCreate(['product_id' => $product->id], $values + ['business_id' => $businessId]);
            }

            return $products->count();
        });
        $skipped = count($data['ids']) - $saved;

        return response()->json(['message' => $skipped ? "$saved saved. $skipped skipped: add a selling price first." : 'Saved.', 'online' => $this->visible($businessId)->count()]);
    }

    public function orders(Request $request)
    {
        $this->guard();
        $businessId = AppController::businessId();
        $status = $request->query('status');
        $search = trim((string) $request->query('search', ''));
        $orders = OnlineOrder::query()->where('business_id', $businessId)->with(['items', 'voucher:id,invoice_number,payment_status,balance_amount'])
            ->when(in_array($status, OnlineOrder::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('order_number', 'like', "%$search%")->orWhere('mobile', 'like', "%$search%")->orWhere('customer_name', 'like', "%$search%")))
            ->latest('id')->paginate(20);
        $slug = OnlineStore::query()->where('business_id', $businessId)->first();
        $orders->through(fn (OnlineOrder $order) => $order->makeHidden(['token', 'submission_key'])->toArray() + ['link' => $slug?->link('order/' . $order->token)]);

        return response()->json(['orders' => $orders, 'counts' => OnlineOrder::query()->where('business_id', $businessId)->groupBy('status')->selectRaw('status, COUNT(*) as total')->pluck('total', 'status')]);
    }

    public function act(Request $request, int $id, OnlineOrderService $orders)
    {
        $this->guard();
        $data = $request->validate(['action' => ['required', Rule::in(['accept', 'bill', 'dispatched', 'delivered', 'cancel'])], 'reason' => ['nullable', 'string', 'max:255']]);
        $order = match ($data['action']) {
            'accept' => $orders->accept($id),
            'bill' => $orders->bill($id),
            'cancel' => $orders->cancel($id, $data['reason'] ?? null),
            default => $orders->advance($id, $data['action']),
        };
        // The bill is made on credit, so a delivered order stays Unpaid until the money is recorded on the bill.
        $due = $data['action'] === 'delivered' && $order->sales_voucher_id
            ? (float) \App\Models\SalesVoucher::query()->whereKey($order->sales_voucher_id)->value('balance_amount') : 0;
        $deliveredNote = $due > 0.004 ? ' If the customer has paid, press “Receive” on the bill so it shows Paid.' : '';

        return response()->json(['message' => ['accept' => 'Order accepted. Its stock is kept aside.', 'bill' => 'Bill made and stock reduced.', 'dispatched' => 'Marked as sent.',
            'delivered' => 'Marked as delivered.' . $deliveredNote, 'cancel' => 'Order cancelled.'][$data['action']]]);
    }

    /** Super Admin: give the store to a company, take it back, or change what it includes. Nothing is deleted. */
    public function grant(Request $request, int $id)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
        abort_unless(CompanyFeatures::ready(), 422, 'Run the online store database update first.');
        abort_unless(DB::table('companies')->where('id', $id)->exists(), 404);
        $data = $request->validate(['enabled' => ['required', 'boolean'], 'expires_on' => ['nullable', 'date'], 'products' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'themes' => ['required', 'array', 'min:1'], 'themes.*' => [Rule::in(array_keys(OnlineStore::THEMES))], 'domain' => ['nullable', 'string', 'max:190']]);
        $domain = null;
        if (filled($data['domain'] ?? null)) {
            $domain = StoreDomains::normalize($data['domain']);
            $bad = fn (string $text) => ValidationException::withMessages(['domain' => $text]);
            throw_if(!$domain, $bad('That is not a web address. Write it like www.theirshop.com'));
            throw_if(StoreDomains::reserved($domain), $bad('That address belongs to Bill IQ itself. Use the shop\'s own address.'));
            $taken = CompanyFeature::query()->where('feature', CompanyFeatures::ONLINE_STORE)->where('business_id', '!=', $id)->where('limits->domain', $domain)->exists();
            throw_if($taken, $bad('Another company already uses this address.'));
        }
        $before = StoreDomains::normalize($this->features->get($id, CompanyFeatures::ONLINE_STORE)?->limits['domain'] ?? null);
        CompanyFeature::query()->updateOrCreate(['business_id' => $id, 'feature' => CompanyFeatures::ONLINE_STORE], ['enabled' => $data['enabled'], 'expires_on' => $data['expires_on'] ?? null,
            'limits' => ['products' => $data['products'] ?? null, 'themes' => array_values($data['themes']), 'domain' => $domain], 'updated_by' => $request->user()->id]);
        StoreDomains::forget($before, $domain);

        return back()->with('success', $data['enabled'] ? 'Online store is on for this company.' . ($domain ? " Its own address is $domain." : '') : 'Online store is off for this company. Its data is kept.');
    }

    private function visible(int $businessId)
    {
        return OnlineProduct::query()->where('business_id', $businessId)->where('is_visible', true);
    }

    private function guard(): void
    {
        abort_unless(AppController::canOpen('online-store') && $this->features->enabled(AppController::businessId(), CompanyFeatures::ONLINE_STORE), 403, 'The online store is not part of your plan.');
    }
}
