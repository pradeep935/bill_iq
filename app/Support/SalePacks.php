<?php

namespace App\Support;

/**
 * Rates for smaller quantities of a product, for example sugar 100 g, 250 g and 500 g of a product sold in KG.
 * Each row says: up to this quantity (in the product's unit) charge this rate per unit. A row without a rate
 * is only a quick quantity button and keeps the usual selling price. A row may also carry an MRP per unit,
 * printed on the bill; without one the product's own MRP is used. Rows with pack_price
 * are fixed packs, with quantity expressed in the product's base stock unit.
 */
class SalePacks
{
    /** Packs as sent to a billing screen: what a pack costs the business stays on the server. */
    public static function forBilling(mixed $rows): array
    {
        return array_map(fn (array $pack) => array_diff_key($pack, ['pack_cost' => true, 'packing_cost' => true]), self::clean($rows));
    }

    /** The product's fixed pack of this size and name; two packs (jar and refill) may share a size. */
    public static function fixed(mixed $rows, float $quantity, string $label): ?array
    {
        foreach (self::clean($rows) as $pack) {
            if (isset($pack['pack_price']) && abs($pack['quantity'] - $quantity) < 0.0005 && $pack['label'] === trim($label)) {
                return $pack;
            }
        }

        return null;
    }

    public static function clean(mixed $rows): array
    {
        if (is_string($rows)) {
            $rows = json_decode($rows, true);
        }

        $packs = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $quantity = round((float) ($row['quantity'] ?? 0), 3);
            if ($quantity <= 0) {
                continue;
            }
            $rate = (float) ($row['rate'] ?? 0);
            $mrp = (float) ($row['mrp'] ?? 0);
            $fixed = isset($row['pack_price']) && is_numeric($row['pack_price']);
            // Fixed packs can share a size. Only quantity rates share a threshold.
            $key = $fixed ? count($packs) : 'rate:' . $quantity;
            $packs[$key] = [
                'quantity' => $quantity,
                'label' => trim((string) ($row['label'] ?? '')),
                'rate' => $rate > 0 ? round($rate, 2) : null,
            ] + ($mrp > 0 ? ['mrp' => round($mrp, 2)] : [])
                + ($fixed ? ['pack_price' => round((float) $row['pack_price'], 2)] : [])
                + (isset($row['pack_cost']) && is_numeric($row['pack_cost'])
                    ? ['pack_cost' => round((float) $row['pack_cost'], 2)]
                    : [])
                // Packing material (pouch, jar, label) for this pack, kept apart from its goods cost.
                + ((float) ($row['packing_cost'] ?? 0) > 0
                    ? ['packing_cost' => round((float) $row['packing_cost'], 2)]
                    : []);
        }

        usort($packs, fn (array $a, array $b) => $a['quantity'] <=> $b['quantity']);

        return $packs;
    }
}
