<?php

namespace App\Support;

use App\Models\Product;
use App\Models\Unit;

/**
 * Goods bought in a bigger pack and kept in a smaller unit, for example 1 Bag = 50 KG. Only the purchase screen
 * uses it to work out quantity and rate; stock and accounts are always in the product's own unit.
 */
class PackPurchase
{
    public const UNITS = ['BAG', 'BOX', 'CTN', 'PKT', 'DOZ', 'CAN', 'TIN', 'JAR', 'BTL'];

    private static array $units = [];

    /** All packs of a business, by product id, with the product's own unit. */
    public static function forBusiness(int $businessId): array
    {
        return Product::query()
            ->where(fn ($q) => $q->where('business_id', $businessId)->orWhere(fn ($legacy) => $legacy->whereNull('business_id')->where('company_id', $businessId)))
            ->whereNotNull('secondary_unit_id')
            ->where('conversion_factor', '>', 1)
            ->get()
            ->mapWithKeys(fn (Product $product) => ($pack = self::of($product)) ? [$product->id => $pack + ['unit' => ProductUnit::name($product)]] : [])
            ->all();
    }

    /** @return array{code: string, name: string, size: float}|null */
    public static function of(Product $product): ?array
    {
        $unitId = (int) ($product->getAttributes()['secondary_unit_id'] ?? 0);
        $size = (float) ($product->getAttributes()['conversion_factor'] ?? 0);
        if (!$unitId || $size <= 1) {
            return null;
        }
        $unit = self::$units[$unitId] ??= Unit::query()->find($unitId);

        return $unit && in_array($unit->code, self::UNITS, true) ? ['code' => (string) $unit->code, 'name' => (string) ($unit->name ?: $unit->code), 'size' => $size] : null;
    }
}
