<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductPackingRule;
use App\Models\SalesVoucher;
use App\Support\ProductUnit;
use App\Support\SalePacks;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PackingService
{
    public function __construct(private StockService $stock)
    {
    }

    public function options(Product $product): array
    {
        if (!$product->auto_consume_packing) {
            return [];
        }

        return $product->packingRules->map(fn ($rule) => [
                'material_id' => $rule->material_id,
                'variant_id' => $rule->product_variant_id,
                'pack_factor' => $rule->pack_factor,
                'name' => $rule->material->name,
                'size' => $rule->material->packing_size,
                'unit' => ProductUnit::name($rule->material),
                'quantity' => (float) $rule->quantity,
                'capacity' => $rule->capacity === null ? null : (float) $rule->capacity,
                'enabled' => $rule->enabled,
                'active' => !$rule->material->trashed() && $rule->material->status === 'active',
            ])->values()->all();
    }

    public static function snapshotRules(string $field): array
    {
        return [
            $field => ['nullable', 'array:factor,count,price,label', 'required_array_keys:factor,count,price,label'],
            "$field.factor" => ["required_with:$field", 'numeric', 'min:0.001', 'max:1000000', 'decimal:0,3'],
            "$field.count" => ["required_with:$field", 'integer', 'min:1', 'max:1000000'],
            "$field.price" => ["required_with:$field", 'numeric', 'min:0', 'max:100000000', 'decimal:0,2'],
            "$field.label" => ["required_with:$field", 'string', 'max:40'],
        ];
    }

    public function configuredPackFactor(Product $product, mixed $snapshot, int $index): ?float
    {
        if ($snapshot === null) {
            return null;
        }

        $field = "items.$index.pack_snapshot";
        Validator::make(['items' => [$index => ['pack_snapshot' => $snapshot]]], self::snapshotRules($field))->validate();

        foreach (SalePacks::clean($product->sale_packs) as $pack) {
            if (isset($pack['pack_price']) && $pack['quantity'] === (float) $snapshot['factor']) {
                return $pack['quantity'];
            }
        }

        throw ValidationException::withMessages(["$field.factor" => 'Choose a configured fixed pack for this product.']);
    }

    public function consume(SalesVoucher $sale): void
    {
        $rules = ProductPackingRule::query()
            ->whereIn('product_id', $sale->items->pluck('product_id'))
            ->lockForUpdate()->get()->groupBy('product_id');
        $needed = [];

        foreach ($sale->items as $index => $item) {
            if (!$item->product || $item->product->is_packing_material) {
                throw ValidationException::withMessages(["items.$index.product_id" => 'Packing materials are for internal use.']);
            }

            $variants = $item->product->variantItems()->lockForUpdate();
            if ($item->product_variant_id ? !$variants->whereKey($item->product_variant_id)->first(['id']) : $variants->first(['id'])) {
                throw ValidationException::withMessages(["items.$index.product_variant_id" => 'Choose a valid variant for this product.']);
            }

            $factor = $this->configuredPackFactor($item->product, $item->pack_snapshot, $index);
            $options = $this->matchingRules($rules->get($item->product_id, collect()), (int) $item->product_variant_id, $factor)
                ->where('enabled', true);
            $selection = $item->packing_selection ?? [];
            if (!$item->product->auto_consume_packing || $options->isEmpty()) {
                continue;
            }

            $quantity = (float) $item->quantity + (float) $item->free_quantity;
            $factor = (float) ($options->first()->pack_factor ?? 1);
            $fixedUnits = $quantity / $factor;
            $flexible = $options->whereNotNull('capacity')->keyBy('material_id');
            $covered = 0.0;
            $selected = [];

            foreach ($selection as $pack) {
                $id = $pack['material_id'];
                $rule = $flexible->get($id);
                if (!$rule || isset($selected[$id])) {
                    throw ValidationException::withMessages(["items.$index.packing_selection" => 'Select each configured packing size at most once.']);
                }
                $selected[$id] = (int) $pack['count'];
                $covered += $selected[$id] * (float) $rule->capacity;
            }

            if ($flexible->isNotEmpty() && abs($covered - $quantity) > 0.0005) {
                throw ValidationException::withMessages(["items.$index.packing_selection" =>
                    "Select packing sizes for {$item->product->name} covering {$quantity} " . ProductUnit::name($item->product) . '.']);
            }

            foreach ($options as $rule) {
                $units = $rule->capacity === null ? $fixedUnits : ($selected[$rule->material_id] ?? 0);
                $required = $units * (float) $rule->quantity;
                if ($required > 0) {
                    $needed[$rule->material_id] = ($needed[$rule->material_id] ?? 0) + $required;
                }
            }
        }

        if (!$needed) {
            return;
        }

        $materials = Product::query()->withTrashed()->whereIn('id', array_keys($needed))
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($materials as $material) {
            $quantity = round($needed[$material->id], 3);
            if ($quantity <= 0) {
                continue;
            }
            $scope = [
                'business_id' => $sale->business_id,
                'branch_id' => $sale->branch_id,
                'warehouse_id' => $sale->warehouse_id,
                'product_id' => $material->id,
                'product_variant_id' => null,
                'batch_id' => null,
            ];
            $available = $material->status === 'active' && !$material->trashed()
                ? max(0, round($this->stock->getCurrentStock($scope) - $this->stock->getActiveReservedQuantity($scope, null, true), 3))
                : 0.0;
            $remarks = 'Packing for ' . $sale->invoice_number;
            if ($available < $quantity) {
                $user = Auth::user();
                if (!$sale->packing_override_reason || !$user || !($user->isAdmin() || $user->isSuperAdmin())) {
                    throw ValidationException::withMessages(['packing_stock' =>
                        "Insufficient stock for {$material->name}: {$available} available, {$quantity} required."]);
                }
                AuditLogger::record([
                    'module_name' => 'Sales',
                    'record_id' => $sale->id,
                    'action_type' => 'Update',
                    'business_id' => $sale->business_id,
                    'summary' => "{$remarks}. {$material->name}: {$available} issued, {$quantity} required. Override: {$sale->packing_override_reason}",
                    'changes' => array_map(
                        fn ($field, $value) => ['field_name' => $field, 'new_value' => $value],
                        ['invoice_number', 'packing_material_id', 'packing_material', 'requested_quantity', 'issued_quantity', 'packing_override_reason'],
                        [$sale->invoice_number, $material->id, $material->name, $quantity, $available, $sale->packing_override_reason],
                    ),
                ], required: true);
                $quantity = $available;
            }
            if ($quantity > 0) {
                $this->stock->decreaseStock($scope + [
                    'transaction_type' => 'packing_consumption',
                    'reference_type' => SalesVoucher::class,
                    'reference_id' => $sale->id,
                    'quantity' => $quantity,
                    'unit_cost' => $this->stock->getAverageCost($scope),
                    'transaction_date' => $sale->invoice_date,
                    'remarks' => $remarks,
                ]);
            }
        }
    }

    private function matchingRules(Collection $rules, int $variant, ?float $factor): Collection
    {
        $rules = $rules->filter(fn ($rule) => (int) $rule->product_variant_id === $variant
            || $rule->product_variant_id === null);
        if ($variant && $rules->contains(fn ($rule) => (int) $rule->product_variant_id === $variant
            && ($rule->pack_factor === null || (float) $rule->pack_factor === $factor))) {
            $rules = $rules->where('product_variant_id', $variant);
        }

        $exact = $rules->filter(fn ($rule) => $factor > 0 && (float) $rule->pack_factor === $factor);

        return $exact->isNotEmpty() ? $exact : $rules->whereNull('pack_factor');
    }
}
