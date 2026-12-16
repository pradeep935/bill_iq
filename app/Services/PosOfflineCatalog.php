<?php

namespace App\Services;

use App\Http\Controllers\AppController;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Warehouse;
use App\Support\ProductUnit;
use App\Support\SalePacks;
use Illuminate\Database\Eloquent\Builder;

class PosOfflineCatalog
{
    public function __construct(
        private StockService $stock,
        private SalesBatchAllocator $batches,
        private InvoiceDocumentRenderer $renderer,
    ) {}

    public function settings(array $scope, Branch $branch, Warehouse $warehouse): array
    {
        $context = AppController::context();
        $businessId = $scope['business_id'];
        $methods = PaymentMethod::query()->where('status', 'active')
            ->where(fn ($query) => $query->whereNull('business_id')->orWhere('business_id', $businessId))
            ->orderBy('name')->get(['id', 'name', 'type']);

        return [
            'settings' => $context['settings'] + [
                'offline_checkout_version' => 1,
                'offline_max_catalog_age_minutes' => config('pos.max_catalog_age_minutes'),
                'offline_authorized_until' => now()->addMinutes(config('pos.max_offline_authorization_minutes'))->toISOString(),
                'business' => $context['business'],
                'branch' => $branch->only(['id', 'name', 'code', 'city', 'address', 'state', 'state_id']),
                'warehouse' => $warehouse->only(['id', 'name', 'code', 'branch_id']),
                'payment_methods' => $methods,
                'print_profile' => $this->renderer->offlinePrintProfile($businessId, $branch->getAttributes()) + [
                    'default_print_format' => $context['settings']['default_print_format'],
                    'auto_print_after_payment' => $context['settings']['auto_print_after_payment'],
                ],
            ],
        ];
    }

    public function products(array $scope, int $after, int $limit): array
    {
        $businessId = $scope['business_id'];
        $products = Product::query()->where('status', 'active')->where('is_packing_material', false)
            ->where(fn ($query) => $query->where('business_id', $businessId)->orWhere('company_id', $businessId))
            ->with([
                'unit',
                'packingRules',
                'variantItems' => fn ($query) => $query->where('business_id', $businessId),
                'barcodes' => fn ($query) => $query->where('business_id', $businessId)
                    ->where('is_active', true)->where(fn ($status) => $status->whereNull('status')->orWhere('status', 'active')),
            ]);

        return $this->page($products, $after, $limit, fn (Product $product) => $this->product($product, $scope));
    }

    public function customers(array $scope, int $after, int $limit): array
    {
        $fields = ['id', 'customer_name', 'customer_code', 'customer_type', 'gst_type', 'state_id', 'gstin', 'price_type'];
        $customers = Customer::query()->select($fields)->where('business_id', $scope['business_id'])->where('status', 'active');

        return $this->page($customers, $after, $limit, fn (Customer $customer) => $customer->only($fields));
    }

    private function page(Builder $query, int $after, int $limit, callable $present): array
    {
        $rows = $query->where('id', '>', $after)->orderBy('id')->limit($limit + 1)->get();
        $page = $rows->take($limit);

        return [
            'items' => $page->map($present)->values(),
            'next_after' => $rows->count() > $limit ? (int) $page->last()->id : null,
        ];
    }

    private function product(Product $product, array $scope): array
    {
        $stockScope = array_intersect_key($scope, array_flip(['business_id', 'branch_id', 'warehouse_id']))
            + ['product_id' => $product->id];
        $batchTracked = $product->batch_required || in_array($product->tracking_type, ['batch', 'batch_expiry', 'batch_serial'], true);
        $tracked = $product->product_type !== 'service' && $product->item_type !== 'non_stock' && ($product->track_inventory ?? true);
        $stock = [$this->stockSnapshot($stockScope, $tracked, $batchTracked)];
        $variants = $product->variantItems->map->only(['id', 'sku', 'barcode'])->values();
        foreach ($product->variantItems as $variant) {
            $stock[] = $this->stockSnapshot($stockScope + ['product_variant_id' => $variant->id], $tracked, $batchTracked);
        }
        $aliases = array_filter(array_map('trim', explode(',', (string) $product->extra_barcodes)));
        $barcodes = collect([$product->primary_barcode, $product->barcode, ...$aliases])->filter()
            ->map(fn ($barcode) => ['barcode' => $barcode, 'product_variant_id' => null, 'batch_id' => null])
            ->concat($variants->filter(fn ($variant) => filled($variant['barcode']))->map(fn ($variant) => [
                'barcode' => $variant['barcode'], 'product_variant_id' => $variant['id'], 'batch_id' => null,
            ]))
            ->concat($product->barcodes->map->only(['barcode', 'product_variant_id', 'batch_id']))
            ->keyBy('barcode')->values();

        return [
            'id' => $product->id,
            'name' => $product->name,
            'short_name' => $product->short_name,
            'sku' => $product->sku,
            'barcode' => $product->primary_barcode ?: $product->barcode,
            'barcodes' => $barcodes,
            'unit_id' => ProductUnit::id($product),
            'unit' => ProductUnit::name($product),
            'hsn_code' => $product->hsn_code ?: $product->hsn,
            'selling_rate' => (float) ($product->selling_price ?: $product->sale_price ?: $product->default_selling_price),
            'wholesale_rate' => (float) $product->wholesale_price ?: null,
            'prices' => [
                'wholesale' => (float) ($product->wholesale_price ?: $product->selling_price ?: $product->sale_price ?: $product->default_selling_price),
                'dealer' => (float) ($product->dealer_price ?: $product->selling_price ?: $product->sale_price ?: $product->default_selling_price),
                'online' => (float) ($product->online_price ?: $product->selling_price ?: $product->sale_price ?: $product->default_selling_price),
            ],
            'mrp' => $product->mrp !== null ? (float) $product->mrp : null,
            'sale_packs' => SalePacks::forBilling($product->sale_packs),
            // Choosing which packing sizes to use needs the online screen.
            'requires_packing_selection' => (bool) $product->auto_consume_packing
                && $product->packingRules->contains(fn ($rule) => $rule->enabled && $rule->capacity !== null),
            'gst_rate' => (float) $product->gst_rate,
            'cess_rate' => (float) $product->cess_rate,
            'tax_inclusive' => (bool) $product->tax_inclusive,
            'product_type' => $product->product_type,
            'item_type' => $product->item_type,
            'tracking_type' => $product->tracking_type ?: 'none',
            'batch_required' => (bool) $product->batch_required,
            'serial_required' => VoucherSerialService::tracked($product),
            'allow_negative_stock' => (bool) $product->allow_negative_stock,
            'variants' => $variants,
            'stock' => $stock,
        ];
    }

    private function stockSnapshot(array $scope, bool $tracked, bool $batchTracked): array
    {
        $batches = $tracked && $batchTracked ? $this->batches->eligible($scope)->all() : [];
        $available = $batchTracked
            ? round(array_sum(array_column($batches, 'available_stock')), 3)
            : ($tracked ? $this->stock->getAvailableToSell($scope + ['batch_id' => null, 'product_variant_id' => null]) : null);

        return [
            'product_variant_id' => $scope['product_variant_id'] ?? null,
            'available_stock' => $tracked ? $available : null,
            'batches' => $batches,
        ];
    }
}
