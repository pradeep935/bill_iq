<?php

namespace App\Services;

use App\Http\Controllers\AppController;
use App\Models\Brand;
use App\Models\HsnTaxRate;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductBatch;
use App\Models\HsnMaster;
use App\Models\ProductImage;
use App\Models\ProductPrice;
use App\Models\ProductSerial;
use App\Models\ProductSerialNumber;
use App\Models\ProductVariant;
use App\Models\ProductVariantItem;
use App\Models\ProductVariantValue;
use App\Services\MasterDataService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ProductMasterService
{
    public function list(array $filters): LengthAwarePaginator
    {
        $businessId = $this->businessId();
        $perPage = min(max((int) ($filters['per_page'] ?? 15), 1), 100);

        return $this->baseQuery($businessId)
            ->when(!empty($filters['search']), function (Builder $query) use ($filters) {
                $search = trim((string) $filters['search']);

                $query->where(function (Builder $inner) use ($search) {
                    foreach (['name', 'product_name', 'sku', 'primary_barcode', 'barcode', 'hsn_code', 'hsn'] as $column) {
                        if (Schema::hasColumn('products', $column)) {
                            $inner->orWhere($column, 'like', '%' . $search . '%');
                        }
                    }

                    if (Schema::hasTable('product_barcodes')) {
                        $inner->orWhereHas('barcodes', function (Builder $barcodeQuery) use ($search) {
                            $barcodeQuery->where('barcode', 'like', '%' . $search . '%');
                        });
                    }
                });
            })
            ->when(!empty($filters['category']), function (Builder $query) use ($filters) {
                $category = $filters['category'];
                $categoryLabel = null;

                if (is_numeric($category) && Schema::hasTable('product_categories')) {
                    $nameColumn = Schema::hasColumn('product_categories', 'category_name') ? 'category_name' : 'name';
                    $categoryLabel = DB::table('product_categories')
                        ->where('id', (int) $category)
                        ->value($nameColumn);
                }

                $query->where(function (Builder $inner) use ($category, $categoryLabel) {
                    if (Schema::hasColumn('products', 'category')) {
                        $inner->where('category', $category);

                        if ($categoryLabel) {
                            $inner->orWhere('category', $categoryLabel);
                        }
                    }

                    if (is_numeric($category) && Schema::hasColumn('products', 'category_id')) {
                        $inner->orWhere('category_id', (int) $category);
                    }
                });
            })
            ->when(!empty($filters['brand']), function (Builder $query) use ($filters) {
                $brand = $filters['brand'];
                $brandName = is_numeric($brand) && Schema::hasTable('brands')
                    ? Brand::query()->where('id', (int) $brand)->value('name')
                    : null;

                $query->where(function (Builder $inner) use ($brand, $brandName) {
                    if (Schema::hasColumn('products', 'brand')) {
                        $inner->where('brand', $brand);

                        if ($brandName) {
                            $inner->orWhere('brand', $brandName);
                        }
                    }

                    if (is_numeric($brand) && Schema::hasColumn('products', 'brand_id')) {
                        $inner->orWhere('brand_id', (int) $brand);
                    }
                });
            })
            ->when(!empty($filters['unit']), function (Builder $query) use ($filters) {
                $unit = $filters['unit'];
                $unitLabels = [];

                if (is_numeric($unit) && Schema::hasTable('units')) {
                    $unitRow = DB::table('units')
                        ->where('id', (int) $unit)
                        ->first(array_values(array_filter(
                            ['code', 'name', 'symbol'],
                            fn (string $column) => Schema::hasColumn('units', $column)
                        )));
                    $unitLabels = array_filter([
                        $unitRow->code ?? null,
                        $unitRow->name ?? null,
                        $unitRow->symbol ?? null,
                    ]);
                }

                $query->where(function (Builder $inner) use ($unit, $unitLabels) {
                    if (Schema::hasColumn('products', 'unit')) {
                        $inner->where('unit', $unit);

                        foreach ($unitLabels as $unitLabel) {
                            $inner->orWhere('unit', $unitLabel);
                        }
                    }

                    if (is_numeric($unit) && Schema::hasColumn('products', 'unit_id')) {
                        $inner->orWhere('unit_id', (int) $unit);
                    }
                });
            })
            ->when(!empty($filters['product_type']) && Schema::hasColumn('products', 'product_type'), fn (Builder $query) => $query->where('product_type', $filters['product_type']))
            ->when(!empty($filters['item_type']) && Schema::hasColumn('products', 'item_type'), fn (Builder $query) => $query->where('item_type', $filters['item_type']))
            ->when(isset($filters['gst_rate']) && $filters['gst_rate'] !== '', fn (Builder $query) => $query->where('gst_rate', $filters['gst_rate']))
            ->when(!empty($filters['is_sample']) && Schema::hasColumn('products', 'is_sample'), fn (Builder $query) => $query->where('is_sample', true))
            ->when(!empty($filters['price_missing']), fn (Builder $query) => $query->where(fn (Builder $inner) => $this->withoutSellingPrice($inner)))
            ->when(!empty($filters['status']), function (Builder $query) use ($filters) {
                if ($filters['status'] === 'deleted') {
                    if (Schema::hasColumn('products', 'deleted_at')) {
                        $query->onlyTrashed();
                    }
                    return;
                }

                if ($filters['status'] !== 'all') {
                    $query->where('status', $filters['status']);
                }
            })
            ->latest('id')
            ->paginate($perPage);
    }

    public function find(int $productId, bool $withTrashed = false): Product
    {
        $query = $this->baseQuery($this->businessId());

        if ($withTrashed) {
            $query->withTrashed();
        }

        return $query->where('id', $productId)->firstOrFail();
    }

    public function create(array $data): Product
    {
        return DB::transaction(function () use ($data) {
            $product = new Product();
            $this->fillProduct($product, $data);
            $this->setProductColumn($product, 'created_by', Auth::id());
            $product->save();
            $this->syncChildren($product, $data);
            $this->recordHsnUsage($product);
            $this->auditProductTaxChange($product, 'product_tax_configuration_created', [], $product->only(['hsn_master_id', 'hsn_id', 'hsn_tax_rate_id', 'gst_rate', 'cess_rate', 'taxability', 'tax_source']));

            return $this->freshProduct($product);
        });
    }

    public function update(Product $product, array $data): Product
    {
        return DB::transaction(function () use ($product, $data) {
            $product = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $oldTax = $product->only(['hsn_master_id', 'hsn_id', 'hsn_tax_rate_id', 'gst_rate', 'cess_rate', 'taxability', 'tax_source']);
            $this->fillProduct($product, $data);
            $product->save();
            $this->syncChildren($product, $data);
            $this->recordHsnUsage($product);
            $this->auditProductTaxChange($product, 'product_tax_configuration_updated', $oldTax, $product->only(['hsn_master_id', 'hsn_id', 'hsn_tax_rate_id', 'gst_rate', 'cess_rate', 'taxability', 'tax_source']));

            return $this->freshProduct($product);
        });
    }

    public function duplicate(Product $product): Product
    {
        return DB::transaction(function () use ($product) {
            $copy = $product->replicate();
            $copy->name = $product->name . ' Copy';
            $copy->product_name = ($product->product_name ?: $product->name) . ' Copy';
            $copy->sku = $this->uniqueSku($product->sku);
            $copy->barcode = null;
            $copy->primary_barcode = null;
            $copy->extra_barcodes = null;
            $copy->status = 'inactive';
            $this->setProductColumn($copy, 'created_by', Auth::id());
            $this->setProductColumn($copy, 'updated_by', Auth::id());
            $copy->save();

            foreach ($product->prices as $price) {
                $copy->prices()->create(Arr::except($price->toArray(), ['id', 'product_id', 'created_at', 'updated_at', 'deleted_at']));
            }

            foreach ($product->images as $image) {
                $copy->images()->create(Arr::except($image->toArray(), ['id', 'product_id', 'created_at', 'updated_at', 'deleted_at']));
            }

            foreach ($product->variants as $variant) {
                $variantCopy = $copy->variants()->create(Arr::except($variant->toArray(), ['id', 'product_id', 'created_at', 'updated_at', 'deleted_at']));

                foreach ($variant->values as $value) {
                    $variantCopy->values()->create(Arr::except($value->toArray(), ['id', 'variant_id', 'created_at', 'updated_at']));
                }
            }

            return $this->freshProduct($copy);
        });
    }

    public function softDelete(Product $product): void
    {
        DB::transaction(function () use ($product) {
            $product = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            if ($product->is_packing_material) {
                throw ValidationException::withMessages(['product' => 'Set the packing material to Inactive to preserve its stock and movement history.']);
            }
            $this->deleteProductChildren($product);
            $product->delete();
        });
    }

    public function restore(Product $product): Product
    {
        $product->restore();

        return $this->freshProduct($product);
    }

    public function forceDelete(Product $product): void
    {
        DB::transaction(function () use ($product) {
            if ($product->is_packing_material || $product->packingRules()->exists()) {
                throw ValidationException::withMessages(['product' => 'Packing materials and products with packing rules cannot be permanently deleted.']);
            }
            $this->deleteProductChildren($product);
            $product->forceDelete();
        });
    }

    public function bulkStatus(array $ids, string $status): int
    {
        $payload = [
            'status' => $status,
            'updated_at' => now(),
        ];

        if (Schema::hasColumn('products', 'updated_by')) {
            $payload['updated_by'] = Auth::id();
        }

        return $this->baseQuery($this->businessId())
            ->whereIn('id', $ids)
            ->update($payload);
    }

    public function present(Product $product): array
    {
        return [
            'id' => $product->id,
            'name' => $product->name,
            'product_name' => $product->product_name ?: $product->name,
            'short_name' => $product->short_name,
            'product_type' => $product->product_type ?: 'goods',
            'item_type' => $product->item_type ?: 'stock',
            'category_id' => $product->category_id,
            'sub_category_id' => $product->sub_category_id,
            'brand_id' => $product->brand_id,
            'unit_id' => $product->unit_id,
            'hsn_id' => $product->hsn_id,
            'hsn_master_id' => $product->hsn_master_id ?: $product->hsn_id,
            'hsn_tax_rate_id' => $product->hsn_tax_rate_id,
            'category' => $product->category,
            'subcategory' => $product->subcategory,
            'brand' => $product->brand,
            'variant' => $product->variant,
            'unit' => $product->unit ?: 'PCS',
            'description' => $product->description,
            'sku' => $product->sku,
            'primary_barcode' => $product->primary_barcode ?: $product->barcode,
            'extra_barcodes' => $product->extra_barcodes,
            'hsn_code' => $product->hsn_code ?: $product->getAttribute('hsn'),
            'taxability' => $product->taxability ?: (((float) $product->gst_rate > 0) ? 'taxable' : 'nil_rated'),
            'gst_rate' => (float) $product->gst_rate,
            'cess_rate' => (float) ($product->cess_rate ?: 0),
            'tax_source' => $product->tax_source,
            'reverse_charge' => $product->reverse_charge ?: 'no',
            'tax_inclusive' => (bool) $product->tax_inclusive,
            'invoice_description' => $product->invoice_description,
            'is_packing_material' => (bool) $product->is_packing_material,
            'packing_size' => $product->packing_size,
            'cost_price' => (float) ($product->cost_price ?: $product->purchase_price ?: $product->default_purchase_price),
            'packing_cost' => (float) ($product->packing_cost ?: 0),
            'selling_price' => (float) ($product->selling_price ?: $product->sale_price ?: $product->default_selling_price),
            'mrp' => $product->mrp !== null ? (float) $product->mrp : null,
            'wholesale_price' => (float) ($product->wholesale_price ?: 0),
            'dealer_price' => (float) ($product->dealer_price ?: 0),
            'online_price' => (float) ($product->online_price ?: 0),
            'sale_packs' => \App\Support\SalePacks::clean($product->sale_packs),
            'pack_unit' => \App\Support\PackPurchase::of($product)['code'] ?? '',
            'pack_size' => \App\Support\PackPurchase::of($product)['size'] ?? null,
            'opening_stock' => (float) $product->opening_stock,
            'minimum_stock' => (float) ($product->minimum_stock ?: 0),
            'reorder_stock' => (float) ($product->reorder_stock ?: $product->reorder_level ?: 0),
            'maximum_stock' => (float) ($product->maximum_stock ?: 0),
            'tracking_type' => $product->tracking_type ?: 'none',
            'weight' => $product->weight !== null ? (float) $product->weight : null,
            'length' => $product->length !== null ? (float) $product->length : null,
            'width' => $product->width !== null ? (float) $product->width : null,
            'height' => $product->height !== null ? (float) $product->height : null,
            'expiry_required' => (bool) $product->expiry_required,
            'batch_required' => (bool) $product->batch_required,
            'serial_required' => (bool) $product->serial_required,
            'is_sample' => (bool) ($product->is_sample ?? false),
            'status' => $product->status ?: 'active',
            'deleted_at' => optional($product->deleted_at)->toDateTimeString(),
            'barcodes' => $this->relationValues($product, 'barcodes')->map(fn (ProductBarcode $barcode) => [
                'id' => $barcode->id,
                'barcode' => $barcode->barcode,
                'barcode_type' => $barcode->barcode_type ?: $barcode->type,
                'is_primary' => (bool) $barcode->is_primary,
            ])->values(),
            'prices' => $this->relationValues($product, 'prices')->map(fn (ProductPrice $price) => [
                'id' => $price->id,
                'price_type' => $price->price_type,
                'price' => (float) $price->price,
            ])->values(),
            'images' => $this->relationValues($product, 'images')->map(fn (ProductImage $image) => [
                'id' => $image->id,
                'image_path' => $image->image_path,
                'image_type' => $image->image_type,
                'sort_order' => $image->sort_order,
                'is_primary' => (bool) $image->is_primary,
            ])->values(),
            'variants' => $this->relationValues($product, 'variants')->map(fn (ProductVariant $variant) => [
                'id' => $variant->id,
                'variant_name' => $variant->variant_name,
                'values' => $variant->values->pluck('value')->values(),
            ])->values(),
            'variant_items' => $this->relationValues($product, 'variantItems')->map(fn (ProductVariantItem $item) => [
                'id' => $item->id,
                'sku' => $item->sku,
                'barcode' => $item->barcode,
                'purchase_price' => (float) $item->purchase_price,
                'selling_price' => (float) $item->selling_price,
                'mrp' => $item->mrp !== null ? (float) $item->mrp : null,
                'current_stock' => (float) $item->current_stock,
            ])->values(),
            'batches' => $this->relationValues($product, 'batches')->map(fn (ProductBatch $batch) => [
                'id' => $batch->id,
                'batch_no' => $batch->batch_no ?: $batch->batch_number,
                'manufacturing_date' => optional($batch->manufacturing_date)->format('Y-m-d'),
                'expiry_date' => optional($batch->expiry_date)->format('Y-m-d'),
                'purchase_price' => (float) ($batch->purchase_price ?: $batch->cost_price),
                'selling_price' => (float) ($batch->selling_price ?: 0),
                'quantity' => (float) ($batch->quantity ?: 0),
            ])->values(),
            'serials' => $this->productSerialValues($product)->map(fn ($serial) => [
                'id' => $serial->id,
                'serial_number' => $serial->serial_number,
                'status' => $serial->status,
            ])->values(),
        ];
    }

    // Business-wide counts for the cards above the product list.
    public function cards(): array
    {
        $businessId = $this->businessId();
        $total = fn () => $this->baseQuery($businessId);

        return [
            'total' => $total()->count(),
            'active' => $total()->where('status', 'active')->count(),
            'inactive' => $total()->where('status', 'inactive')->count(),
            'price_missing' => $total()->where(fn (Builder $inner) => $this->withoutSellingPrice($inner))->count(),
        ];
    }

    private function withoutSellingPrice(Builder $query): void
    {
        // Packing materials are not sold, so their price of zero is not missing.
        $query->where('is_packing_material', false)
            ->where(fn (Builder $a) => $a->whereNull('selling_price')->orWhere('selling_price', '<=', 0))
            ->where(fn (Builder $b) => $b->whereNull('sale_price')->orWhere('sale_price', '<=', 0));
    }

    public function presentPaginator(LengthAwarePaginator $paginator): array
    {
        return [
            'products' => $paginator->getCollection()
                ->map(fn (Product $product) => $this->present($product))
                ->values(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ];
    }

    public function references(): array
    {
        $references = app(MasterDataService::class)->references(['hsn_codes', 'gst_rate_slabs']);

        return array_merge($references, [
            'categories' => $this->categoryOptions(null),
            'sub_categories' => $this->categoryOptions('sub'),
            'brands' => $this->brandOptions(),
            'units' => $this->unitOptions(),
        ]);
    }

    private function fillProduct(Product $product, array $data): void
    {
        $user = auth()->user();
        $canManagePacking = $user && ($user->isAdmin() || $user->isSuperAdmin());
        if (!empty($data['is_packing_material']) && !$product->is_packing_material) {
            abort_unless($canManagePacking, 403);
            if ($product->exists && $product->packingRules()->exists()) {
                throw ValidationException::withMessages(['is_packing_material' => 'Remove the product packing rules before making it a packing material.']);
            }
            $product->is_packing_material = true;
        }

        if ($product->is_packing_material) {
            abort_unless($canManagePacking, 403);
            if ($data['product_type'] !== 'goods' || $data['item_type'] !== 'stock'
                || $data['tracking_type'] !== 'none' || !empty($data['variant_items'])
                || (array_key_exists('track_inventory', $data) && !$data['track_inventory'])
                || (float) $data['selling_price'] !== 0.0) {
                throw ValidationException::withMessages(['is_packing_material' => 'Packing materials require untracked stock goods with a selling price of zero.']);
            }
            if ($canManagePacking && array_key_exists('packing_size', $data)) {
                $product->packing_size = $data['packing_size'];
            }
            $product->allow_negative_stock = false;
        }

        $businessId = $this->businessId();
        $name = $data['name'];
        $hsnId = $data['hsn_master_id'] ?? $data['hsn_id'] ?? null;
        $isService = $data['product_type'] === 'service';
        $hsn = $hsnId
            ? HsnMaster::query()
                ->where('business_id', $businessId)
                ->where('code_type', $isService ? 'SAC' : 'HSN')
                ->find($hsnId)
            : null;
        $itemType = $isService ? 'non_stock' : $data['item_type'];
        $trackingType = $isService ? 'none' : $data['tracking_type'];

        $this->setProductColumn($product, 'business_id', $businessId);
        $this->setProductColumn($product, 'company_id', $businessId);
        $this->setProductColumn($product, 'tenant_id', $businessId);

        $this->setProductColumn($product, 'name', $name);
        $this->setProductColumn($product, 'product_name', $data['product_name'] ?? $name);
        $this->setProductColumn($product, 'short_name', $data['short_name'] ?? null);
        $this->setProductColumn($product, 'product_type', $data['product_type']);
        $this->setProductColumn($product, 'item_type', $itemType);
        $this->setProductColumn($product, 'category_id', $data['category_id'] ?? null);
        $this->setProductColumn($product, 'sub_category_id', $data['sub_category_id'] ?? null);
        $brand = null;

        if (!empty($data['brand_id'])) {
            $brand = Brand::query()
                ->where(function (Builder $query) use ($businessId) {
                    $query->whereNull('business_id')->orWhere('business_id', $businessId);
                })
                ->find($data['brand_id']);
        }

        $this->setProductColumn($product, 'brand_id', $brand?->id);
        // The unit record follows the unit chosen on the form, or bills and purchases keep the old one.
        $unitText = strtoupper(trim((string) ($data['unit'] ?? '')));
        $chosenUnit = $unitText === '' ? null : (\App\Models\Unit::query()->whereRaw('UPPER(code) = ?', [$unitText])->value('id')
            ?: \App\Models\Unit::query()->create(['code' => $unitText, 'name' => ucfirst(strtolower($unitText)), 'status' => 'active'])->id);
        $this->setProductColumn($product, 'unit_id', $chosenUnit ?: ($data['unit_id'] ?? null));
        $this->setProductColumn($product, 'hsn_id', $hsnId);
        $this->setProductColumn($product, 'hsn_master_id', $hsnId);
        $this->setProductColumn($product, 'category', $data['category'] ?? null);
        $this->setProductColumn($product, 'subcategory', $data['subcategory'] ?? null);
        $this->setProductColumn($product, 'brand', $brand?->name ?: ($data['brand'] ?? null));
        $this->setProductColumn($product, 'variant', $data['variant'] ?? null);
        $this->setProductColumn($product, 'unit', $data['unit']);
        $this->setProductColumn($product, 'description', $data['description'] ?? null);
        $this->setProductColumn($product, 'sku', $data['sku']);
        $this->setProductColumn($product, 'barcode', $data['primary_barcode'] ?? null);
        $this->setProductColumn($product, 'primary_barcode', $data['primary_barcode'] ?? null);
        $this->setProductColumn($product, 'extra_barcodes', $data['extra_barcodes'] ?? null);
        $hsnCode = $hsn ? $hsn->hsn_code : ($data['hsn_code'] ?? null);
        $this->setProductColumn($product, 'hsn', $hsnCode);
        $this->setProductColumn($product, 'hsn_code', $hsnCode);
        [$taxRule, $taxSource] = $this->resolveProductTaxRule($hsn, $data);
        $taxability = $taxRule ? $taxRule->taxability : $data['taxability'];
        $gstRate = $taxRule ? $taxRule->gst_rate : ($data['gst_rate'] ?? 0);
        $cessRate = $taxRule ? $taxRule->cess_rate : ($data['cess_rate'] ?? 0);
        $this->setProductColumn($product, 'hsn_tax_rate_id', $taxRule?->id);
        $this->setProductColumn($product, 'taxability', $taxability);
        $this->setProductColumn($product, 'gst_rate', $gstRate);
        $this->setProductColumn($product, 'cess_rate', $cessRate);
        $this->setProductColumn($product, 'tax_source', $taxSource);
        $this->setProductColumn($product, 'tax_confirmed_by', Auth::id());
        $this->setProductColumn($product, 'tax_confirmed_at', now());
        $this->setProductColumn($product, 'tax_override_reason', $data['tax_override_reason'] ?? null);
        $this->setProductColumn($product, 'tax_override_reference', $data['tax_override_reference'] ?? null);
        $this->setProductColumn($product, 'reverse_charge', $data['reverse_charge']);
        $this->setProductColumn($product, 'tax_inclusive', (bool) ($data['tax_inclusive'] ?? false));
        $this->setProductColumn($product, 'invoice_description', $data['invoice_description'] ?? null);
        $this->setProductColumn($product, 'purchase_price', $data['cost_price'] ?? 0);
        $this->setProductColumn($product, 'default_purchase_price', $data['cost_price'] ?? 0);
        $this->setProductColumn($product, 'cost_price', $data['cost_price'] ?? 0);
        // Only touched when the form sends it, so other callers keep the saved packing cost.
        if (array_key_exists('packing_cost', $data)) {
            $this->setProductColumn($product, 'packing_cost', $data['packing_cost'] ?: 0);
        }
        $this->setProductColumn($product, 'sale_price', $data['selling_price']);
        $this->setProductColumn($product, 'default_selling_price', $data['selling_price']);
        $this->setProductColumn($product, 'selling_price', $data['selling_price']);
        $this->setProductColumn($product, 'mrp', ($data['mrp'] ?? null) ?: 0);
        $this->setProductColumn($product, 'wholesale_price', $data['wholesale_price'] ?? 0);
        $this->setProductColumn($product, 'dealer_price', $data['dealer_price'] ?? 0);
        $this->setProductColumn($product, 'online_price', $data['online_price'] ?? 0);
        if (array_key_exists('pack_size', $data) && Schema::hasColumn('products', 'conversion_factor')) {
            $size = (float) $data['pack_size'];
            $unitId = null;
            if ($size > 1) {
                $unitId = \App\Models\Unit::query()->where('code', $data['pack_unit'] ?? '')->value('id');
                if (!$unitId) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['pack_unit' => 'Choose the packing, such as Bag or Box.']);
                }
            }
            $this->setProductColumn($product, 'secondary_unit_id', $unitId);
            $this->setProductColumn($product, 'conversion_factor', $unitId ? $size : null);
        }
        if (array_key_exists('sale_packs', $data)) {
            $packs = \App\Support\SalePacks::clean($data['sale_packs']);
            if ($packs && !Schema::hasColumn('products', 'sale_packs')) {
                throw \Illuminate\Validation\ValidationException::withMessages(['sale_packs' => 'Packing rates need the latest database update. Please ask your administrator.']);
            }
            $this->setProductColumn($product, 'sale_packs', $packs ? json_encode($packs) : null);
        }
        $openingStock = $this->shouldStoreOpeningStockOnProduct()
            ? ($isService ? 0 : ($data['opening_stock'] ?? 0))
            : ($product->exists ? ($product->opening_stock ?? 0) : 0);
        $this->setProductColumn($product, 'opening_stock', $openingStock);
        $this->setProductColumn($product, 'minimum_stock', $isService ? 0 : ($data['minimum_stock'] ?? 0));
        $this->setProductColumn($product, 'reorder_stock', $isService ? 0 : ($data['reorder_stock'] ?? 0));
        $this->setProductColumn($product, 'reorder_level', $isService ? 0 : ($data['reorder_stock'] ?? $data['minimum_stock'] ?? 0));
        $this->setProductColumn($product, 'maximum_stock', $isService ? 0 : ($data['maximum_stock'] ?? 0));
        if ($product->exists) {
            $wasBatchTracked = $product->batch_required || in_array($product->tracking_type, ['batch','batch_expiry','batch_serial'], true);
            $willBatchTrack = !$isService && (!empty($data['batch_required']) || in_array($trackingType, ['batch','batch_expiry','batch_serial'], true));
            if ($wasBatchTracked !== $willBatchTrack && DB::table('stock_ledgers')->where('product_id',$product->id)
                ->selectRaw('SUM(quantity_in - quantity_out) as balance')->groupBy('branch_id','warehouse_id','batch_id','stock_status')->havingRaw('ABS(SUM(quantity_in - quantity_out)) > 0.0001')->exists()) {
                throw ValidationException::withMessages(['tracking_type'=>'Clear existing stock through inventory operations before changing batch tracking.']);
            }
        }
        $this->setProductColumn($product, 'tracking_type', $trackingType);
        $this->setProductColumn($product, 'track_inventory', !$isService && $itemType === 'stock');
        $this->setProductColumn($product, 'weight', $data['weight'] ?? null);
        $this->setProductColumn($product, 'length', $data['length'] ?? null);
        $this->setProductColumn($product, 'width', $data['width'] ?? null);
        $this->setProductColumn($product, 'height', $data['height'] ?? null);
        $this->setProductColumn($product, 'expiry_required', !$isService && (bool) ($data['expiry_required'] ?? false));
        $this->setProductColumn($product, 'batch_required', !$isService && (bool) ($data['batch_required'] ?? false));
        $this->setProductColumn($product, 'serial_required', !$isService && (bool) ($data['serial_required'] ?? false));
        $this->setProductColumn($product, 'is_sample', (bool) ($data['is_sample'] ?? false));
        $this->setProductColumn($product, 'status', $data['status']);
        $this->setProductColumn($product, 'updated_by', Auth::id());
    }

    private function setProductColumn(Product $product, string $column, mixed $value): void
    {
        if (Schema::hasColumn('products', $column)) {
            $product->{$column} = $value;
        }
    }

    private function resolveProductTaxRule(?HsnMaster $hsn, array $data): array
    {
        if (!$hsn || !Schema::hasTable('hsn_tax_rates') || !Schema::hasColumn('hsn_tax_rates', 'verification_status')) {
            return [null, $data['tax_source'] ?? 'manual_confirmation'];
        }

        if (($data['tax_source'] ?? null) === 'override') {
            return [null, 'override'];
        }

        $rules = HsnTaxRate::query()
            ->where('hsn_id', $hsn->id)
            ->where('status', 'active')
            ->where('verification_status', 'verified')
            ->whereDate('effective_from', '<=', now()->toDateString())
            ->where(function (Builder $query) {
                $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', now()->toDateString());
            })
            ->get();

        if (!empty($data['hsn_tax_rate_id'])) {
            $selectedRule = $rules->firstWhere('id', (int) $data['hsn_tax_rate_id']);

            if ($selectedRule) {
                return [$selectedRule, 'verified_rule'];
            }
        }

        if ($rules->count() === 1) {
            return [$rules->first(), 'verified_rule'];
        }

        return [null, $data['tax_source'] ?? 'manual_confirmation'];
    }

    private function recordHsnUsage(Product $product): void
    {
        $hsnId = $product->hsn_master_id ?: $product->hsn_id;

        if (!$hsnId || !Schema::hasTable('business_hsn_usage')) {
            return;
        }

        $businessId = (int) ($product->business_id ?: $product->company_id ?: $this->businessId());
        $now = now();
        $keys = [
            'business_id' => $businessId,
            'hsn_id' => $hsnId,
        ];

        if (Schema::hasColumn('business_hsn_usage', 'product_id')) {
            $keys['product_id'] = $product->id;
        }

        $existing = DB::table('business_hsn_usage')->where($keys)->first();

        if ($existing) {
            DB::table('business_hsn_usage')
                ->where('id', $existing->id)
                ->update([
                    'usage_count' => DB::raw('COALESCE(usage_count, 0) + 1'),
                    'last_used_at' => $now,
                    'updated_at' => $now,
                ]);

            return;
        }

        DB::table('business_hsn_usage')->insert(array_merge($keys, [
            'usage_count' => 1,
            'last_used_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]));
    }

    private function auditProductTaxChange(Product $product, string $event, array $oldValues, array $newValues): void
    {
        if (!Schema::hasTable('hsn_tax_audit_logs') || $oldValues == $newValues) {
            return;
        }

        DB::table('hsn_tax_audit_logs')->insert(array_filter([
            'business_id' => $product->business_id ?: $product->company_id ?: $this->businessId(),
            'user_id' => Auth::id(),
            'hsn_id' => $product->hsn_master_id ?: $product->hsn_id,
            'hsn_tax_rate_id' => $product->hsn_tax_rate_id ?? null,
            'auditable_type' => Product::class,
            'auditable_id' => $product->id,
            'event' => $event,
            'action' => $event,
            'old_values' => json_encode($oldValues),
            'new_values' => json_encode($newValues),
            'performed_by' => Auth::id(),
            'performed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ], fn ($value) => $value !== null));
    }

    private function syncChildren(Product $product, array $data): void
    {
        $this->syncBarcodes($product, $data);
        $this->syncPrices($product, $data);
        $this->syncImages($product, $data['images'] ?? []);
        $this->syncVariants($product, $data['variants'] ?? []);
        $this->syncVariantItems($product, $data['variant_items'] ?? []);
        $this->syncBatches($product, $data['batches'] ?? []);
        $this->syncSerials($product, $data['serials'] ?? []);
    }

    private function deleteProductChildren(Product $product): void
    {
        $variantIds = Schema::hasTable('product_variants')
            ? $this->childBusinessQuery(ProductVariant::withTrashed(), $product, 'product_variants')
                ->where('product_id', $product->id)
                ->pluck('id')
                ->all()
            : [];

        if ($variantIds && Schema::hasTable('product_variant_values')) {
            DB::table('product_variant_values')
                ->whereIn('variant_id', $variantIds)
                ->delete();
        }

        foreach ([
            [ProductBarcode::query(), 'product_barcodes'],
            [ProductPrice::withTrashed(), 'product_prices'],
            [ProductImage::withTrashed(), 'product_images'],
            [ProductVariant::withTrashed(), 'product_variants'],
            [ProductVariantItem::withTrashed(), 'product_variant_items'],
            [ProductBatch::query(), 'product_batches'],
            [ProductSerial::withTrashed(), 'product_serials'],
        ] as [$query, $table]) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            $this->deleteChildRows($this->childBusinessQuery($query, $product, $table)->where('product_id', $product->id), $table);
        }

        if (Schema::hasTable('product_serial_numbers')) {
            DB::table('product_serial_numbers')
                ->where('product_id', $product->id)
                ->delete();
        }
    }

    private function deleteChildRows(Builder $query, string $table): void
    {
        if (Schema::hasColumn($table, 'deleted_at')) {
            $query->forceDelete();
            return;
        }

        $query->delete();
    }

    private function syncBarcodes(Product $product, array $data): void
    {
        $barcodes = collect($data['barcodes'] ?? []);

        if (!empty($data['primary_barcode'])) {
            $barcodes->prepend([
                'barcode' => $data['primary_barcode'],
                'barcode_type' => 'primary',
                'is_primary' => true,
            ]);
        }

        collect(explode(',', (string) ($data['extra_barcodes'] ?? '')))
            ->map(fn (string $barcode) => trim($barcode))
            ->filter()
            ->each(fn (string $barcode) => $barcodes->push([
                'barcode' => $barcode,
                'barcode_type' => 'alternate',
                'is_primary' => false,
            ]));

        $this->childBusinessQuery(ProductBarcode::query(), $product, 'product_barcodes')
            ->where('product_id', $product->id)
            ->delete();

        $barcodes
            ->filter(fn (array $barcode) => !empty($barcode['barcode']))
            ->unique('barcode')
            ->values()
            ->each(function (array $barcode, int $index) use ($product) {
                ProductBarcode::create($this->childPayload('product_barcodes', $product, [
                    'product_id' => $product->id,
                    'barcode' => $barcode['barcode'],
                    'barcode_type' => $barcode['barcode_type'] ?? 'internal',
                    'type' => $barcode['barcode_type'] ?? 'internal',
                    'quantity' => 1,
                    'is_primary' => (bool) ($barcode['is_primary'] ?? $index === 0),
                    'status' => 'active',
                ]));
            });
    }

    private function syncPrices(Product $product, array $data): void
    {
        $prices = collect([
            ['price_type' => 'Retail', 'price' => $data['selling_price']],
            ['price_type' => 'Wholesale', 'price' => $data['wholesale_price'] ?? 0],
            ['price_type' => 'Dealer', 'price' => $data['dealer_price'] ?? 0],
            ['price_type' => 'Online', 'price' => $data['online_price'] ?? 0],
        ])->merge($data['prices'] ?? []);

        $this->childBusinessQuery(ProductPrice::withTrashed(), $product, 'product_prices')
            ->where('product_id', $product->id)
            ->forceDelete();

        $prices
            ->filter(fn (array $price) => !empty($price['price_type']))
            ->unique('price_type')
            ->each(fn (array $price) => ProductPrice::create($this->childPayload('product_prices', $product, [
                'product_id' => $product->id,
                'price_type' => $price['price_type'],
                'price' => $price['price'] ?? 0,
            ])));
    }

    private function syncImages(Product $product, array $images): void
    {
        $this->childBusinessQuery(ProductImage::withTrashed(), $product, 'product_images')
            ->where('product_id', $product->id)
            ->forceDelete();

        foreach ($images as $index => $image) {
            $path = is_array($image) ? ($image['image_path'] ?? null) : $image;

            if (!$path) {
                continue;
            }

            ProductImage::create($this->childPayload('product_images', $product, [
                'product_id' => $product->id,
                'image_path' => $path,
                'image_type' => is_array($image) ? ($image['image_type'] ?? 'gallery') : 'gallery',
                'sort_order' => is_array($image) ? ($image['sort_order'] ?? $index) : $index,
                'is_primary' => (bool) (is_array($image) ? ($image['is_primary'] ?? $index === 0) : $index === 0),
            ]));
        }
    }

    private function syncVariants(Product $product, array $variants): void
    {
        $this->childBusinessQuery(ProductVariant::withTrashed(), $product, 'product_variants')
            ->where('product_id', $product->id)
            ->forceDelete();

        foreach ($variants as $variant) {
            if (empty($variant['variant_name'])) {
                continue;
            }

            $productVariant = ProductVariant::create($this->childPayload('product_variants', $product, [
                'product_id' => $product->id,
                'variant_name' => $variant['variant_name'],
            ]));

            foreach (($variant['values'] ?? []) as $value) {
                if (!$value) {
                    continue;
                }

                ProductVariantValue::create([
                    'variant_id' => $productVariant->id,
                    'value' => $value,
                ]);
            }
        }
    }

    private function syncVariantItems(Product $product, array $items): void
    {
        $rules = $product->packingRules()->whereNotNull('product_variant_id')->pluck('product_variant_id');
        $retained = $product->variantItems()->whereIn('id', $rules)->get()->keyBy('sku');
        if ($retained->keys()->diff(array_column($items, 'sku'))->isNotEmpty()) {
            throw ValidationException::withMessages(['variant_items' => 'Remove the packing rules for a variant before changing its SKU or removing it.']);
        }

        $this->childBusinessQuery(ProductVariantItem::withTrashed(), $product, 'product_variant_items')
            ->where('product_id', $product->id)->whereNotIn('id', $rules)
            ->forceDelete();

        foreach ($items as $item) {
            if (empty($item['sku'])) {
                continue;
            }

            $payload = $this->childPayload('product_variant_items', $product, [
                'product_id' => $product->id,
                'sku' => $item['sku'],
                'barcode' => $item['barcode'] ?? null,
                'purchase_price' => $item['purchase_price'] ?? 0,
                'selling_price' => $item['selling_price'] ?? 0,
                'mrp' => $item['mrp'] ?? null,
                'current_stock' => $this->shouldStoreOpeningStockOnProduct() ? ($item['current_stock'] ?? 0) : 0,
            ]);
            if ($existing = $retained->get($item['sku'])) {
                unset($payload['current_stock']);
                $existing->update($payload);
            } else {
                ProductVariantItem::create($payload);
            }
        }
    }

    private function syncBatches(Product $product, array $batches): void
    {
        // Lot identities referenced by stock documents must survive product edits.
        foreach ($batches as $batch) {
            if (empty($batch['batch_no'])) continue;
            app(BatchIdentityService::class)->resolve((int) ($product->business_id ?: $product->company_id), $product->id, [
                'batch_id' => $batch['id'] ?? null,
                'batch_number' => $batch['batch_no'],
                'manufacturing_date' => $batch['manufacturing_date'] ?? null,
                'expiry_date' => $batch['expiry_date'] ?? null,
                'unit_cost' => $batch['purchase_price'] ?? 0,
            ]);
        }
    }

    private function syncSerials(Product $product, array $serials): void
    {
        $this->childBusinessQuery(ProductSerialNumber::withTrashed(), $product, 'product_serial_numbers')
            ->where('product_id', $product->id)
            ->forceDelete();

        foreach ($serials as $serial) {
            if (empty($serial['serial_number'])) {
                continue;
            }

            ProductSerialNumber::create($this->childPayload('product_serial_numbers', $product, [
                'product_id' => $product->id,
                'serial_number' => $serial['serial_number'],
                'status' => $serial['status'] ?? 'available',
            ]));
        }
    }

    private function childBusinessQuery(Builder $query, Product $product, string $table): Builder
    {
        foreach (['business_id', 'tenant_id', 'company_id'] as $column) {
            if (Schema::hasColumn($table, $column) && isset($product->{$column})) {
                return $query->where($column, $product->{$column});
            }
        }

        return $query;
    }

    private function childPayload(string $table, Product $product, array $payload): array
    {
        foreach (['business_id', 'tenant_id', 'company_id'] as $column) {
            if (Schema::hasColumn($table, $column) && isset($product->{$column})) {
                $payload[$column] = $product->{$column};
                break;
            }
        }

        return array_filter(
            $payload,
            fn (string $column) => Schema::hasColumn($table, $column),
            ARRAY_FILTER_USE_KEY
        );
    }

    private function baseQuery(int $businessId): Builder
    {
        $query = Product::query();

        if (!Schema::hasColumn('products', 'deleted_at')) {
            $query->withoutGlobalScope(SoftDeletingScope::class);
        }

        return $query
            ->with($this->availableRelations())
            ->where($this->productBusinessColumn(), $businessId);
    }

    private function freshProduct(Product $product): Product
    {
        return $product->fresh($this->availableRelations());
    }

    private function uniqueSku(string $sku): string
    {
        $baseSku = $sku . '-COPY';
        $candidate = $baseSku;
        $counter = 1;
        $businessId = $this->businessId();

        while (
            Product::withTrashed()
                ->where('sku', $candidate)
                ->where($this->productBusinessColumn(), $businessId)
                ->exists()
        ) {
            $counter++;
            $candidate = $baseSku . '-' . $counter;
        }

        return $candidate;
    }

    private function shouldStoreOpeningStockOnProduct(): bool
    {
        return !Schema::hasTable('stock_ledgers') && !Schema::hasTable('opening_stock_entries');
    }

    private function businessId(): int
    {
        return AppController::businessId();
    }

    private function productBusinessColumn(): string
    {
        foreach (['business_id', 'tenant_id', 'company_id'] as $column) {
            if (Schema::hasColumn('products', $column)) {
                return $column;
            }
        }

        return 'id';
    }

    private function categoryOptions(?string $scope): array
    {
        $businessId = $this->businessId();
        $defaults = $scope === 'sub'
            ? ['Android Phones', 'Feature Phones', 'Chargers', 'Cables', 'Consumables', 'Spare Parts', 'Services', 'Other']
            : ['Electronics', 'Mobile Accessories', 'Grocery', 'Stationery', 'Hardware', 'Services', 'Other'];
        $options = collect();

        if (Schema::hasTable('product_categories')) {
            $nameColumn = Schema::hasColumn('product_categories', 'category_name') ? 'category_name' : 'name';
            $businessColumn = Schema::hasColumn('product_categories', 'business_id') ? 'business_id' : 'company_id';

            $options = $options->merge(DB::table('product_categories')
                ->where(function ($query) use ($businessId, $businessColumn) {
                    $query->whereNull($businessColumn)->orWhere($businessColumn, $businessId);
                })
                ->when(Schema::hasColumn('product_categories', 'parent_id'), function ($query) use ($scope) {
                    $scope === 'sub'
                        ? $query->whereNotNull('parent_id')
                        : $query->whereNull('parent_id');
                })
                ->when(Schema::hasColumn('product_categories', 'status'), fn ($query) => $query->where('status', 'active'))
                ->orderBy($nameColumn)
                ->get(['id', $nameColumn . ' as label'])
                ->map(fn ($row) => ['value' => (string) $row->id, 'label' => $row->label, 'id' => $row->id, 'name' => $row->label])
                ->values());
        }

        $column = $scope === 'sub' ? 'subcategory' : 'category';

        if (Schema::hasColumn('products', $column)) {
            $options = $options->merge(DB::table('products')
                ->where($this->productBusinessColumn(), $businessId)
                ->whereNotNull($column)
                ->where($column, '<>', '')
                ->distinct()
                ->orderBy($column)
                ->pluck($column)
                ->map(fn ($value) => ['value' => (string) $value, 'label' => (string) $value, 'name' => (string) $value])
                ->values());
        }

        if ($options->isEmpty()) {
            $options = collect($defaults)
                ->map(fn ($value) => ['value' => $value, 'label' => $value, 'name' => $value]);
        }

        return $options
            ->filter(fn ($option) => !empty($option['label']) && !empty($option['value']))
            ->unique(fn ($option) => strtolower((string) $option['label']))
            ->sortBy('label')
            ->values()
            ->all();
    }

    private function brandOptions(): array
    {
        $businessId = $this->businessId();
        $options = collect();

        if (Schema::hasTable('brands')) {
            $options = $options->merge(Brand::query()
                ->where(function (Builder $query) use ($businessId) {
                    $query->whereNull('business_id')->orWhere('business_id', $businessId);
                })
                ->when(Schema::hasColumn('brands', 'status'), fn (Builder $query) => $query->where('status', 'active'))
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Brand $brand) => [
                    'value' => (string) $brand->id,
                    'label' => $brand->name,
                    'id' => $brand->id,
                    'name' => $brand->name,
                ])
                ->values());
        }

        if (Schema::hasColumn('products', 'brand')) {
            $options = $options->merge(DB::table('products')
                ->where($this->productBusinessColumn(), $businessId)
                ->whereNotNull('brand')
                ->where('brand', '<>', '')
                ->distinct()
                ->orderBy('brand')
                ->pluck('brand')
                ->map(fn ($value) => [
                    'value' => (string) $value,
                    'label' => (string) $value,
                    'name' => (string) $value,
                ])
                ->values());
        }

        return $options
            ->filter(fn ($option) => !empty($option['label']))
            ->unique(fn ($option) => strtolower((string) $option['label']))
            ->sortBy('label')
            ->values()
            ->all();
    }

    private function unitOptions(): array
    {
        $businessId = $this->businessId();
        $options = collect();

        if (Schema::hasTable('units')) {
            $columns = array_values(array_filter(
                ['id', 'code', 'name', 'symbol'],
                fn (string $column) => Schema::hasColumn('units', $column)
            ));

            $options = $options->merge(DB::table('units')
                ->when(Schema::hasColumn('units', 'status'), fn ($query) => $query->where('status', 'active'))
                ->orderBy(Schema::hasColumn('units', 'code') ? 'code' : 'name')
                ->get($columns)
                ->map(function ($unit) {
                    $code = trim((string) ($unit->code ?? ''));
                    $name = trim((string) ($unit->name ?? ''));
                    $symbol = trim((string) ($unit->symbol ?? ''));
                    $value = $code ?: ($symbol ?: ($name ?: (string) $unit->id));
                    $detail = $name && strcasecmp($name, $value) !== 0 ? " ({$value})" : '';

                    return [
                        'id' => $unit->id ?? null,
                        'value' => (string) $value,
                        'label' => ($name ?: $value) . $detail,
                        'name' => $name ?: $value,
                        'code' => $code ?: null,
                        'symbol' => $symbol ?: null,
                    ];
                }));
        }

        if (Schema::hasColumn('products', 'unit')) {
            $options = $options->merge(DB::table('products')
                ->where($this->productBusinessColumn(), $businessId)
                ->whereNotNull('unit')
                ->where('unit', '<>', '')
                ->distinct()
                ->orderBy('unit')
                ->pluck('unit')
                ->map(fn ($value) => [
                    'value' => (string) $value,
                    'label' => (string) $value,
                    'name' => (string) $value,
                    'code' => (string) $value,
                ])
                ->values());
        }

        if ($options->isEmpty()) {
            $options = collect(['PCS', 'NOS', 'BOX', 'PKT', 'SET', 'PAIR', 'KG', 'GM', 'LTR', 'ML', 'MTR', 'HRS'])
                ->map(fn (string $value) => [
                    'value' => $value,
                    'label' => $value,
                    'name' => $value,
                    'code' => $value,
                ]);
        }

        return $options
            ->filter(fn ($option) => !empty($option['label']) && !empty($option['value']))
            ->unique(fn ($option) => strtolower((string) $option['value']))
            ->sortBy('label')
            ->values()
            ->all();
    }

    private function availableRelations(): array
    {
        return array_values(array_filter([
            Schema::hasTable('product_barcodes') ? 'barcodes' : null,
            Schema::hasTable('product_prices') ? 'prices' : null,
            Schema::hasTable('product_images') ? 'images' : null,
            Schema::hasTable('product_variants') ? 'variants.values' : null,
            Schema::hasTable('product_variant_items') ? 'variantItems' : null,
            Schema::hasTable('product_batches') ? 'batches' : null,
            Schema::hasTable('product_serial_numbers') ? 'serialNumbers' : null,
            Schema::hasTable('product_serials') ? 'serials' : null,
        ]));
    }

    private function relationValues(Product $product, string $relation): Collection
    {
        if (!$product->relationLoaded($relation)) {
            return collect();
        }

        return $product->getRelation($relation) ?: collect();
    }

    private function productSerialValues(Product $product): Collection
    {
        $serialNumbers = $this->relationValues($product, 'serialNumbers');

        return $serialNumbers->isNotEmpty()
            ? $serialNumbers
            : $this->relationValues($product, 'serials');
    }
}
