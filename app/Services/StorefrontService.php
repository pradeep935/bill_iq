<?php

namespace App\Services;

use App\Models\OnlineStore;
use App\Models\Product;
use App\Support\ProductUnit;
use App\Support\SalePacks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What a visitor of a store may see and buy. Visitors are not logged in, so everything here takes the business
 * from the store and never from the session. Cost prices and stock numbers must not leave this class.
 */
class StorefrontService
{
    public const MAX_COUNT = 99;

    public function __construct(private StockService $stock, private SalesCalculationService $calculator, private CompanyFeatures $features) {}

    public function open(OnlineStore $store): bool
    {
        return $store->is_published && $store->branch_id && $store->warehouse_id
            && $this->features->enabled((int) $store->business_id, CompanyFeatures::ONLINE_STORE);
    }

    /** The chosen theme, or the first one the company still has. */
    public function theme(OnlineStore $store): string
    {
        $allowed = $this->features->limit((int) $store->business_id, CompanyFeatures::ONLINE_STORE, 'themes') ?: array_keys(OnlineStore::THEMES);

        return in_array($store->theme, $allowed, true) ? $store->theme : $allowed[0];
    }

    /** Products that can be sold online at all: serial numbers and variants need a choice this store does not offer yet. */
    public static function sellable(int $businessId): Builder
    {
        return Product::query()
            ->where(fn (Builder $q) => $q->where('products.business_id', $businessId)->orWhere('products.company_id', $businessId))
            ->where('products.status', 'active')
            ->where('products.is_packing_material', false)
            ->where(fn (Builder $q) => $q->whereNull('products.is_sample')->orWhere('products.is_sample', false))
            ->where(fn (Builder $q) => $q->whereNull('products.serial_required')->orWhere('products.serial_required', false))
            ->where(fn (Builder $q) => $q->whereNull('products.tracking_type')->orWhereNotIn('products.tracking_type', ['serial', 'batch_serial', 'imei']))
            ->whereDoesntHave('variantItems');
    }

    public static function priced(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('products.online_price', '>', 0)->orWhere('products.selling_price', '>', 0)
            ->orWhere('products.sale_packs', 'like', '%"pack_price"%'));
    }

    public function products(OnlineStore $store): Builder
    {
        return self::priced(self::sellable((int) $store->business_id))
            ->join('online_products', 'online_products.product_id', '=', 'products.id')
            ->where('online_products.is_visible', true)
            ->select('products.*', 'online_products.is_featured', 'online_products.seo_title', 'online_products.seo_description')
            ->with(['images', 'brand', 'category']);
    }

    public function categories(OnlineStore $store): Collection
    {
        $ids = $this->products($store)->reorder()->setEagerLoads([])->select('products.category_id')->distinct()->pluck('category_id')->filter();

        return DB::table('product_categories')->whereIn('id', $ids)->orderBy('name')->get(['id', 'name']);
    }

    /**
     * Products sold below their MRP, and the biggest saving among them. Worked out from the real prices, so the store
     * never promises a discount it does not give. Kept for five minutes because every page asks for it.
     *
     * @return array{ids: int[], best: int}
     */
    public function offers(OnlineStore $store): array
    {
        return Cache::remember('store_offers_' . $store->id, 300, function () use ($store) {
            $ids = [];
            $best = 0;
            $rows = $this->products($store)->setEagerLoads([])
                ->where(fn (Builder $q) => $q->where('products.mrp', '>', 0)->orWhere('products.sale_packs', 'like', '%"mrp"%'))->limit(5000)->get();
            foreach ($rows as $product) {
                $off = max([0, ...array_map(fn ($option) => self::percentOff($option['mrp'], $this->line($product, $option, 1)['line_total']), $this->options($product))]);
                if ($off > 0) {
                    $ids[] = $product->id;
                    $best = max($best, $off);
                }
            }

            return ['ids' => $ids, 'best' => $best];
        });
    }

    /** One product picture for each category, for the category tiles. @return array<int, string|null> */
    public function categoryImages(OnlineStore $store): array
    {
        return $this->products($store)->reorder()->setEagerLoads([])
            ->join('product_images', fn ($join) => $join->on('product_images.product_id', '=', 'products.id')->whereNull('product_images.deleted_at'))
            ->whereNotNull('products.category_id')->groupBy('products.category_id')
            ->select('products.category_id')->selectRaw('MIN(product_images.image_path) as path')->toBase()
            ->pluck('path', 'category_id')->map(fn ($path) => self::imageUrl($path))->all();
    }

    /** What the shop promises: its own lines, or facts taken from its settings. @return array<int, array{icon: string, title: string, text: string}> */
    public function highlights(OnlineStore $store): array
    {
        $icons = ['shield', 'truck', 'return', 'help'];
        $own = array_slice(array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $store->highlights)))), 0, 4);
        if ($own) {
            return array_map(function (string $line, int $i) use ($icons) {
                [$title, $text] = array_map('trim', explode('|', $line, 2)) + [1 => ''];

                return ['icon' => $icons[$i], 'title' => $title, 'text' => $text];
            }, $own, array_keys($own));
        }
        $rupees = fn ($value) => '₹' . number_format((float) $value);
        $pay = array_filter([$store->cod_enabled ? 'Cash on delivery' : null, $store->upi_enabled ? 'UPI' : null]);

        return array_values(array_filter([
            $pay ? ['icon' => 'shield', 'title' => 'Easy payment', 'text' => implode(' or ', $pay)] : null,
            ['icon' => 'truck', 'title' => 'Home delivery', 'text' => match (true) {
                (float) $store->delivery_charge <= 0 => 'Free on every order',
                $store->free_delivery_above > 0 => 'Free above ' . $rupees($store->free_delivery_above),
                default => $rupees($store->delivery_charge) . ' per order',
            }],
            trim((string) $store->policy) !== '' ? ['icon' => 'return', 'title' => 'Clear return policy', 'text' => 'Read it before you buy'] : null,
            $store->whatsapp || $store->phone ? ['icon' => 'help', 'title' => 'Need help?', 'text' => $store->whatsapp ? 'Message us on WhatsApp' : 'Call us'] : null,
        ]));
    }

    /** Cards for a list of products, with one stock query for all of them. */
    public function cards(OnlineStore $store, iterable $products): Collection
    {
        $products = collect($products);
        $available = $this->stock->availableToSellMany($this->scope($store), $products->pluck('id')->all());

        return $products->map(fn (Product $product) => $this->card($store, $product, (float) ($available[$product->id] ?? 0)))
            ->filter(fn (array $card) => $card['options'] !== [])->values();
    }

    public function card(OnlineStore $store, Product $product, ?float $available = null): array
    {
        $available ??= (float) ($this->stock->availableToSellMany($this->scope($store), [$product->id])[$product->id] ?? 0);
        $unlimited = $this->unlimited($product);
        $options = array_map(function (array $option) use ($product, $unlimited, $available) {
            $display = $this->line($product, $option, 1)['line_total'];

            return $option + ['display' => $display, 'off' => self::percentOff($option['mrp'], $display),
                'in_stock' => $unlimited || $available + 0.0005 >= $option['units']];
        }, $this->options($product));

        return [
            'id' => $product->id,
            'name' => $product->name,
            'url' => $store->link('p/' . $product->id . '-' . self::slug($product->name)),
            'image' => self::imageUrl($product->images->sortByDesc('is_primary')->first()?->image_path),
            'images' => $product->images->sortByDesc('is_primary')->map(fn ($image) => self::imageUrl($image->image_path))->filter()->values()->all(),
            'brand' => $product->getRelation('brand')?->name,
            'category' => $product->getRelation('category') ? ['id' => $product->getRelation('category')->id, 'name' => $product->getRelation('category')->name] : null,
            'description' => trim(strip_tags((string) $product->description)),
            'sku' => $product->sku,
            'barcode' => $product->primary_barcode ?: $product->barcode,
            'seo_title' => $product->seo_title,
            'seo_description' => $product->seo_description,
            'options' => $options,
            'in_stock' => collect($options)->contains('in_stock', true),
        ];
    }

    /**
     * Ways to buy a product: one unit at the online price, and its fixed packs at their own price. Quantity rates
     * ("up to 500 g") are counter prices for retail customers and are not offered here.
     */
    public function options(Product $product): array
    {
        $unit = ProductUnit::name($product);
        $options = [];
        foreach (SalePacks::clean($product->sale_packs) as $pack) {
            if (($pack['pack_price'] ?? 0) <= 0) {
                continue;
            }
            $label = Str::limit($pack['label'] ?: self::quantityLabel((float) $pack['quantity'], $unit), 40, '');
            $key = 'p' . substr(md5($pack['quantity'] . '|' . $label), 0, 12);
            $options[$key] ??= ['key' => $key, 'label' => $label, 'factor' => (float) $pack['quantity'], 'units' => (float) $pack['quantity'],
                'price' => (float) $pack['pack_price'], 'mrp' => $pack['mrp'] ?? null];
        }
        $price = (float) ($product->online_price ?: 0) ?: (float) ($product->selling_price ?: 0);
        if ($price > 0 && !collect($options)->contains('units', 1.0)) {
            $mrp = (float) ($product->mrp ?: 0);
            $options = ['u' => ['key' => 'u', 'label' => '1 ' . $unit, 'factor' => null, 'units' => 1.0, 'price' => $price, 'mrp' => $mrp > 0 ? $mrp : null]] + $options;
        }

        return array_values(collect($options)->sortBy('units')->all());
    }

    /** One bill line, calculated by the same code that makes the invoice, so the order and its bill always agree. */
    public function line(Product $product, array $option, int $count): array
    {
        return $this->calculator->calculateLineTax($this->billItem([
            'product_id' => $product->id, 'pack_factor' => $option['factor'], 'option_label' => $option['label'], 'count' => $count,
            'price' => $option['price'], 'mrp' => $option['mrp'], 'tax_inclusive' => (bool) $product->tax_inclusive,
            'gst_rate' => (float) $product->gst_rate, 'cess_rate' => (float) $product->cess_rate,
        ]), 'intrastate', 'retail_invoice');
    }

    /** An ordered line in the form the sales bill takes. */
    public function billItem(array $line): array
    {
        $factor = $line['pack_factor'] !== null ? (float) $line['pack_factor'] : null;
        $item = [
            'product_id' => (int) $line['product_id'],
            'quantity' => $factor === null ? (int) $line['count'] : round($factor * $line['count'], 3),
            'selling_rate' => $factor === null ? (float) $line['price'] : round((float) $line['price'] / $factor, 2),
            'mrp' => $line['mrp'] !== null ? (float) $line['mrp'] : null,
            'gst_rate' => (float) $line['gst_rate'],
            'cess_rate' => (float) $line['cess_rate'],
            'tax_inclusive' => (bool) $line['tax_inclusive'],
        ];
        if ($factor !== null) {
            $item['pack_snapshot'] = ['factor' => $factor, 'count' => (int) $line['count'], 'price' => (float) $line['price'], 'label' => $line['option_label']];
        }

        return $item;
    }

    /**
     * The cart priced from the products as they are now. $cart is [product id => [option key => count]].
     * Lines that can no longer be bought are dropped and named in 'removed'.
     */
    public function cart(OnlineStore $store, array $cart): array
    {
        $products = $cart ? $this->products($store)->whereIn('products.id', array_keys($cart))->get()->keyBy('id') : collect();
        $available = $this->stock->availableToSellMany($this->scope($store), $products->keys()->all());
        $lines = $problems = [];
        $removed = 0;
        foreach ($cart as $productId => $chosen) {
            $product = $products->get($productId);
            $options = $product ? collect($this->options($product))->keyBy('key') : collect();
            $needed = 0.0;
            foreach ($chosen as $key => $count) {
                $option = $options->get($key);
                $count = min(self::MAX_COUNT, max(1, (int) $count));
                if (!$option) {
                    $removed++;
                    continue;
                }
                $needed = round($needed + $option['units'] * $count, 3);
                $lines[] = [
                    'product' => $product, 'option' => $option, 'count' => $count,
                    'units' => round($option['units'] * $count, 3),
                    'unit_total' => $this->line($product, $option, 1)['line_total'],
                    'line_total' => $this->line($product, $option, $count)['line_total'],
                    'url' => $store->link('p/' . $product->id . '-' . self::slug($product->name)),
                    'image' => self::imageUrl($product->images->sortByDesc('is_primary')->first()?->image_path),
                ];
            }
            if ($product && $needed > 0 && !$this->unlimited($product) && $needed > ($available[$productId] ?? 0) + 0.0005) {
                $problems[] = "{$product->name}: the quantity you want is not in stock. Reduce it or remove the item.";
            }
        }

        $items = round(array_sum(array_column($lines, 'line_total')), 2);
        $free = $store->free_delivery_above !== null && $items >= (float) $store->free_delivery_above;
        $delivery = $lines && !$free ? (float) $store->delivery_charge : 0.0;
        $grand = round($items + $delivery + $this->calculator->calculateRoundOff($items + $delivery), 2);
        if ($lines && $items < (float) $store->minimum_order) {
            $problems[] = 'The minimum order is ₹' . number_format((float) $store->minimum_order, 2) . '. Please add more items.';
        }

        return ['lines' => $lines, 'items_total' => $items, 'delivery' => $delivery, 'grand_total' => $grand, 'problems' => $problems, 'removed' => $removed];
    }

    public function scope(OnlineStore $store): array
    {
        return ['business_id' => (int) $store->business_id, 'branch_id' => (int) $store->branch_id, 'warehouse_id' => (int) $store->warehouse_id];
    }

    /** Services, untracked goods and goods allowed below zero are never out of stock, the same as on the counter. */
    public function unlimited(Product $product): bool
    {
        $batch = $product->batch_required || in_array($product->tracking_type, ['batch', 'batch_expiry'], true);

        return !self::tracked($product) || (!$batch && (bool) ($product->allow_negative_stock ?? false));
    }

    public static function tracked(Product $product): bool
    {
        return $product->product_type !== 'service' && $product->item_type !== 'non_stock' && (bool) ($product->track_inventory ?? true);
    }

    public static function percentOff(?float $mrp, float $price): int
    {
        return $mrp && $mrp > $price ? (int) floor(($mrp - $price) / $mrp * 100 + 0.0001) : 0;
    }

    /** A drawing for a category that has no product picture yet. */
    public static function categoryIcon(string $name): string
    {
        foreach (['leaf' => 'organic|herb|ayur|tea|plant|seed', 'fruit' => 'fruit|veg|fresh', 'jar' => 'spice|masala|honey|oil|ghee|pickle|jam', 'grain' => 'grain|rice|millet|dal|flour|atta|pulse',
            'bottle' => 'care|beauty|soap|cosmetic|skin|hair', 'home' => 'house|home|kitchen|clean', 'cup' => 'bever|drink|juice|coffee', 'pencil' => 'station|book|pen|office|school',
            'shirt' => 'cloth|fashion|wear|saree|kurta|shirt|textile'] as $icon => $words) {
            if (preg_match("/$words/i", $name)) {
                return $icon;
            }
        }

        return 'bag';
    }

    public static function slug(string $name): string
    {
        return Str::limit(Str::slug($name), 80, '') ?: 'item';
    }

    public static function imageUrl(?string $path): ?string
    {
        if (!$path) {
            return null;
        }
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }
        $path = ltrim($path, '/');

        return !is_file(public_path($path)) && is_file(storage_path('app/public/' . $path)) ? asset('storage/' . $path) : asset($path);
    }

    private static function quantityLabel(float $quantity, string $unit): string
    {
        $small = ['KG' => ['g', 1000], 'KGS' => ['g', 1000], 'LTR' => ['ml', 1000], 'L' => ['ml', 1000], 'MTR' => ['cm', 100]][strtoupper($unit)] ?? null;

        return $small && $quantity < 1 ? round($quantity * $small[1], 3) . ' ' . $small[0] : round($quantity, 3) . ' ' . $unit;
    }
}
