<?php

namespace App\Support;

/** Keeps text readable whatever colour a shop chooses for its store. */
class StoreColor
{
    /** Black or white, whichever reads better on the colour. */
    public static function textOn(string $hex): string
    {
        $light = self::luminance($hex);

        return 1.05 / ($light + 0.05) >= ($light + 0.05) / 0.05 ? '#ffffff' : '#000000';
    }

    /** The colour itself, darkened until it can be read as text on a white page. */
    public static function readable(string $hex): string
    {
        [$r, $g, $b] = self::rgb($hex);
        while (1.05 / (self::luminance(sprintf('#%02x%02x%02x', $r, $g, $b)) + 0.05) < 4.8) {
            [$r, $g, $b] = [(int) ($r * 0.92), (int) ($g * 0.92), (int) ($b * 0.92)];
        }

        return sprintf('#%02x%02x%02x', $r, $g, $b);
    }

    private static function luminance(string $hex): float
    {
        [$r, $g, $b] = array_map(fn ($v) => ($v /= 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, self::rgb($hex));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    private static function rgb(string $hex): array
    {
        return array_map('hexdec', str_split(ltrim($hex, '#'), 2));
    }
}
