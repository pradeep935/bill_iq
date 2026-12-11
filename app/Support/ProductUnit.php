<?php

namespace App\Support;

use App\Models\Product;
use App\Models\Unit;

/**
 * The unit a product is sold in. products.unit (the text chosen in Product Master) shares its name with the
 * unit() relation, so it has to be read as an attribute; older products only have unit_id.
 */
class ProductUnit
{
    private static array $units = [];

    public static function name(Product $product): string
    {
        $text = trim((string) ($product->getAttributes()['unit'] ?? ''));

        return $text !== '' ? $text : (self::unit($product)?->code ?: 'PCS');
    }

    /** The unit record that matches the chosen text, falling back to the stored unit_id. */
    public static function id(Product $product): ?int
    {
        $text = mb_strtolower(trim((string) ($product->getAttributes()['unit'] ?? '')));
        if ($text !== '') {
            self::$units[$text] ??= Unit::query()->whereRaw('LOWER(code) = ?', [$text])->orWhereRaw('LOWER(name) = ?', [$text])->value('id') ?: 0;
            if (self::$units[$text]) {
                return (int) self::$units[$text];
            }
        }

        return $product->unit_id ? (int) $product->unit_id : null;
    }

    private static function unit(Product $product): ?Unit
    {
        return $product->relationLoaded('unit')
            ? $product->getRelation('unit')
            : ($product->unit_id ? $product->unit()->first() : null);
    }
}
