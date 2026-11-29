<?php
// SPDX-License-Identifier: MIT
declare(strict_types=1);

namespace Klxm\ConsentKitBase;

/** Colour helpers: normalized hex and WCAG 2.x contrast */
final class Color
{
    /** #RGB / RRGGBB / #RRGGBB → #RRGGBB (upper case) or null */
    public static function hex(mixed $v): ?string
    {
        $s = strtoupper(trim((string) $v));
        if (preg_match('~^#?([0-9A-F]{3})$~', $s, $m)) {
            $s = '#' . $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2];
        }
        if ('' !== $s && '#' !== $s[0]) {
            $s = '#' . $s;
        }

        return preg_match('~^#[0-9A-F]{6}$~', $s) ? $s : null;
    }

    /** Contrast ratio 1–21 (rounded to 2 decimals); invalid colours count as black */
    public static function contrast(string $a, string $b): float
    {
        [$x, $y] = [self::luminance($a), self::luminance($b)];

        return round((max($x, $y) + 0.05) / (min($x, $y) + 0.05), 2);
    }

    public static function luminance(string $hex): float
    {
        $hex = ltrim(self::hex($hex) ?? '#000000', '#');
        $c = array_map(static fn (int $i): float => hexdec(substr($hex, $i, 2)) / 255, [0, 2, 4]);
        $c = array_map(static fn (float $x): float => $x <= 0.04045 ? $x / 12.92 : (($x + 0.055) / 1.055) ** 2.4, $c);

        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }
}
