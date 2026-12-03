<?php

namespace App\Support;

/** The same matching and ordering for every "type to find a product" box. */
class ProductSearch
{
    /** Enough to show every pack size and variety of one grain or brand. */
    public const LIMIT = 50;

    /** Add inside the OR group of a search: the words may be apart, so "kodo poha" finds "Kodo Millet Poha". */
    public static function orWords($query, string $search): void
    {
        $words = preg_split('/\s+/', trim($search), -1, PREG_SPLIT_NO_EMPTY);

        if (count($words) < 2) {
            return;
        }

        $query->orWhere(function ($all) use ($words) {
            foreach ($words as $word) {
                $all->where('name', 'like', '%' . $word . '%');
            }
        });
    }

    /** Names that start with what was typed come first, then A to Z, so the list never cuts at random. */
    public static function order($query, string $search)
    {
        $search = trim($search);

        return $query
            ->orderByRaw('CASE WHEN name LIKE ? THEN 0 WHEN name LIKE ? THEN 1 ELSE 2 END', [$search . '%', '%' . $search . '%'])
            ->orderByRaw('LOWER(name)')
            ->orderBy('id');
    }
}
