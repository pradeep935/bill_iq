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
