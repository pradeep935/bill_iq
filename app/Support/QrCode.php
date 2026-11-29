<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * A small QR code maker (byte mode, error correction M, versions 1 to 10: up to 213 bytes), enough for a UPI
 * payment link on a bill. Returns an image that both the browser print and the PDF can draw.
 */
class QrCode
{
    private const ECC_PER_BLOCK = [1 => 10, 16, 26, 18, 24, 16, 18, 22, 22, 26];
    private const BLOCKS = [1 => 1, 1, 1, 2, 2, 4, 4, 4, 5, 5];

    private int $size;
    private array $modules = [];
    private array $isFunction = [];

    /** PNG where the server can make one (the PDF draws it correctly), otherwise SVG. */
    public static function dataUri(string $text): string
    {
        if (!function_exists('imagecreate')) {
            return self::svgDataUri($text);
        }
        $grid = self::matrix($text);
        $size = count($grid);
        $scale = 6;
        $quiet = 4;
        $image = imagecreate(($size + $quiet * 2) * $scale, ($size + $quiet * 2) * $scale);
        imagecolorallocate($image, 255, 255, 255); // the first colour is the background
        $black = imagecolorallocate($image, 0, 0, 0);
        foreach ($grid as $y => $row) {
            foreach ($row as $x => $dark) {
                if ($dark) {
                    $left = ($x + $quiet) * $scale;
                    $top = ($y + $quiet) * $scale;
                    imagefilledrectangle($image, $left, $top, $left + $scale - 1, $top + $scale - 1, $black);
                }
            }
        }
        ob_start();
        imagepng($image);

        return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
    }

    public static function svgDataUri(string $text): string
    {
        $grid = self::matrix($text);
        $size = count($grid);
        $quiet = 4;
        $path = '';
        foreach ($grid as $y => $row) {
            foreach ($row as $x => $dark) {
                if ($dark) {
                    $path .= 'M' . ($x + $quiet) . ' ' . ($y + $quiet) . 'h1v1h-1z';
                }
            }
        }
        $total = $size + $quiet * 2;
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . ($total * 4) . '" height="' . ($total * 4) . '" viewBox="0 0 ' . $total . ' ' . $total . '" shape-rendering="crispEdges">'
            . '<rect width="' . $total . '" height="' . $total . '" fill="#ffffff"/><path d="' . $path . '" fill="#000000"/></svg>';

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /** @return array<int, array<int, bool>> rows of dark and light squares */
    public static function matrix(string $text): array
    {
        $length = strlen($text);
        for ($version = 1; $version <= 10; $version++) {
            $countBits = $version < 10 ? 8 : 16;
            if (4 + $countBits + $length * 8 <= self::dataCodewords($version) * 8) {
                $code = new self($version);

                return $code->build($version, $text, $countBits);
            }
        }

        throw new InvalidArgumentException('Text is too long for this QR code.');
    }

    private function __construct(int $version)
    {
        $this->size = $version * 4 + 17;
        $this->modules = array_fill(0, $this->size, array_fill(0, $this->size, false));
        $this->isFunction = $this->modules;
    }

    private function build(int $version, string $text, int $countBits): array
    {
        $bits = '0100' . str_pad(decbin(strlen($text)), $countBits, '0', STR_PAD_LEFT);
        foreach (str_split($text) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }
        $capacity = self::dataCodewords($version) * 8;
        $bits .= str_repeat('0', min(4, $capacity - strlen($bits)));
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
        for ($pad = 0xEC; strlen($bits) < $capacity; $pad ^= 0xEC ^ 0x11) {
            $bits .= str_pad(decbin($pad), 8, '0', STR_PAD_LEFT);
        }
        $data = array_map('bindec', str_split($bits, 8));

        $this->drawFunctionPatterns($version);
        $this->drawCodewords($this->withErrorCorrection($version, $data));

        // Of the eight masks, keep the one that is easiest to scan.
        $best = null;
        $bestScore = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $this->applyMask($mask);
            $this->drawFormatBits($mask);
            $score = $this->penalty();
            if ($score < $bestScore) {
                [$best, $bestScore] = [$mask, $score];
            }
            $this->applyMask($mask); // undo
        }
        $this->applyMask($best);
        $this->drawFormatBits($best);

        return $this->modules;
    }

    private static function totalCodewords(int $version): int
    {
        $modules = (16 * $version + 128) * $version + 64;
        if ($version >= 2) {
            $align = intdiv($version, 7) + 2;
            $modules -= (25 * $align - 10) * $align - 55;
            if ($version >= 7) {
                $modules -= 36;
            }
        }

        return intdiv($modules, 8);
    }

    private static function dataCodewords(int $version): int
    {
        return self::totalCodewords($version) - self::ECC_PER_BLOCK[$version] * self::BLOCKS[$version];
    }

    private function withErrorCorrection(int $version, array $data): array
    {
        $blocks = self::BLOCKS[$version];
        $eccLength = self::ECC_PER_BLOCK[$version];
        $total = self::totalCodewords($version);
        $shortBlocks = $blocks - $total % $blocks;
        $shortData = intdiv($total, $blocks) - $eccLength;
        $divisor = $this->divisor($eccLength);

        $dataBlocks = $eccBlocks = [];
        for ($i = 0, $offset = 0; $i < $blocks; $i++) {
            $length = $shortData + ($i < $shortBlocks ? 0 : 1);
            $block = array_slice($data, $offset, $length);
            $offset += $length;
            $dataBlocks[] = $block;
            $eccBlocks[] = $this->remainder($block, $divisor);
        }

        $result = [];
        for ($i = 0; $i <= $shortData; $i++) {
            foreach ($dataBlocks as $block) {
                if (isset($block[$i])) {
                    $result[] = $block[$i];
                }
            }
        }
        for ($i = 0; $i < $eccLength; $i++) {
            foreach ($eccBlocks as $block) {
                $result[] = $block[$i];
            }
        }

        return $result;
    }

    private function multiply(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = (($z << 1) ^ (($z >> 7) * 0x11D)) & 0xFF;
            $z ^= (($y >> $i) & 1) * $x;
        }

        return $z;
    }

    private function divisor(int $degree): array
    {
        $result = array_fill(0, $degree, 0);
        $result[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $result[$j] = $this->multiply($result[$j], $root) ^ ($result[$j + 1] ?? 0);
            }
            $root = $this->multiply($root, 2);
        }

        return $result;
    }

    private function remainder(array $data, array $divisor): array
    {
        $result = array_fill(0, count($divisor), 0);
        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($result);
            $result[] = 0;
            foreach ($divisor as $i => $coefficient) {
                $result[$i] ^= $this->multiply($coefficient, $factor);
            }
        }

        return $result;
    }

    private function set(int $x, int $y, bool $dark): void
    {
        $this->modules[$y][$x] = $dark;
        $this->isFunction[$y][$x] = true;
    }

    private function drawFunctionPatterns(int $version): void
    {
        for ($i = 0; $i < $this->size; $i++) {
            $this->set(6, $i, $i % 2 === 0);
            $this->set($i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$this->size - 4, 3], [3, $this->size - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    $distance = max(abs($dx), abs($dy));
                    if ($x >= 0 && $x < $this->size && $y >= 0 && $y < $this->size) {
                        $this->set($x, $y, $distance !== 2 && $distance !== 4);
                    }
                }
            }
        }
        if ($version >= 2) {
            $count = intdiv($version, 7) + 2;
            $step = (int) ceil(($version * 4 + 4) / ($count * 2 - 2)) * 2;
            $positions = [6];
            for ($position = $this->size - 7; count($positions) < $count; $position -= $step) {
                array_splice($positions, 1, 0, [$position]);
            }
            $last = $count - 1;
            foreach ($positions as $i => $cx) {
                foreach ($positions as $j => $cy) {
                    if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                        continue; // a finder pattern is there
                    }
                    for ($dy = -2; $dy <= 2; $dy++) {
                        for ($dx = -2; $dx <= 2; $dx++) {
                            $this->set($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1);
                        }
                    }
                }
            }
        }
        $this->drawFormatBits(0); // reserves the squares
        if ($version >= 7) {
            $remainder = $version;
            for ($i = 0; $i < 12; $i++) {
                $remainder = ($remainder << 1) ^ (($remainder >> 11) * 0x1F25);
            }
            $bits = $version << 12 | $remainder;
            for ($i = 0; $i < 18; $i++) {
                $dark = (($bits >> $i) & 1) === 1;
                $a = $this->size - 11 + $i % 3;
                $b = intdiv($i, 3);
                $this->set($a, $b, $dark);
                $this->set($b, $a, $dark);
            }
        }
    }

    private function drawFormatBits(int $mask): void
    {
        $data = $mask; // error correction level M is 00
        $remainder = $data;
        for ($i = 0; $i < 10; $i++) {
            $remainder = ($remainder << 1) ^ (($remainder >> 9) * 0x537);
        }
        $bits = ($data << 10 | $remainder) ^ 0x5412;
        $bit = fn (int $i): bool => (($bits >> $i) & 1) === 1;

        for ($i = 0; $i <= 5; $i++) {
            $this->set(8, $i, $bit($i));
        }
        $this->set(8, 7, $bit(6));
        $this->set(8, 8, $bit(7));
        $this->set(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->set(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->set($this->size - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->set(8, $this->size - 15 + $i, $bit($i));
        }
        $this->set(8, $this->size - 8, true);
    }

    private function drawCodewords(array $codewords): void
    {
        $i = 0;
        $total = count($codewords) * 8;
        for ($right = $this->size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vertical = 0; $vertical < $this->size; $vertical++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $y = (($right + 1) & 2) === 0 ? $this->size - 1 - $vertical : $vertical;
                    if (!$this->isFunction[$y][$x] && $i < $total) {
                        $this->modules[$y][$x] = (($codewords[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }
    }

    private function applyMask(int $mask): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                $invert = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => $x * $y % 2 + $x * $y % 3 === 0,
                    6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
                    default => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
                };
                if ($invert && !$this->isFunction[$y][$x]) {
                    $this->modules[$y][$x] = !$this->modules[$y][$x];
                }
            }
        }
    }

    private function penalty(): int
    {
        $lines = [];
        $dark = 0;
        for ($y = 0; $y < $this->size; $y++) {
            $row = $column = '';
            for ($x = 0; $x < $this->size; $x++) {
                $row .= $this->modules[$y][$x] ? '1' : '0';
                $column .= $this->modules[$x][$y] ? '1' : '0';
                $dark += $this->modules[$y][$x] ? 1 : 0;
            }
            $lines[] = $row;
            $lines[] = $column;
        }

        $score = 0;
        foreach ($lines as $line) {
            preg_match_all('/0{5,}|1{5,}/', $line, $runs);
            foreach ($runs[0] as $run) {
                $score += strlen($run) - 2;
            }
            // Patterns that look like a finder square.
            $score += 40 * (substr_count($line, '10111010000') + substr_count($line, '00001011101'));
        }
        for ($y = 0; $y < $this->size - 1; $y++) {
            for ($x = 0; $x < $this->size - 1; $x++) {
                $colour = $this->modules[$y][$x];
                if ($colour === $this->modules[$y][$x + 1] && $colour === $this->modules[$y + 1][$x] && $colour === $this->modules[$y + 1][$x + 1]) {
                    $score += 3;
                }
            }
        }

        return $score + 10 * intdiv(abs($dark * 20 - $this->size * $this->size * 10), $this->size * $this->size);
    }
}
