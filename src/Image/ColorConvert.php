<?php

declare(strict_types=1);

namespace Epskit\Image;

/**
 * Simple, profile-free color conversions used for previews.
 *
 * CMYK → RGB uses the device formula R = (1 - C)(1 - K); it is not color-managed, so results differ
 * from an ICC-based conversion (expected for previews). Lab (D50) → sRGB follows the CIE formulas with a
 * Bradford D50→D65 adaptation.
 */
final class ColorConvert
{
    /** @var array<int, string>|null product table: index (a << 8) | b → chr(round(a * b / 255)) */
    private static ?array $mul = null;

    public static function cmykToRgb(string $cmyk): string
    {
        $mul = self::$mul ??= self::buildMul();
        $len = strlen($cmyk);
        $out = [];
        for ($i = 0; $i < $len; $i += 4) {
            $k = (255 - ord($cmyk[$i + 3])) << 8;
            $out[] = $mul[$k | (255 - ord($cmyk[$i]))] . $mul[$k | (255 - ord($cmyk[$i + 1]))] . $mul[$k | (255 - ord($cmyk[$i + 2]))];
        }

        return implode('', $out);
    }

    public static function labToRgb(string $lab): string
    {
        $len = strlen($lab);
        $out = [];
        $cache = [];
        for ($i = 0; $i < $len; $i += 3) {
            $key = substr($lab, $i, 3);
            if (!isset($cache[$key])) {
                $cache[$key] = self::labPixel(ord($key[0]) * 100 / 255, ord($key[1]) - 128, ord($key[2]) - 128);
                if (count($cache) > 65536) {
                    $cache = [];
                }
            }
            $out[] = $cache[$key];
        }

        return implode('', $out);
    }

    private static function labPixel(float $l, float $a, float $b): string
    {
        $fy = ($l + 16) / 116;
        $fx = $fy + $a / 500;
        $fz = $fy - $b / 200;
        $inv = static fn (float $t): float => $t > 6 / 29 ? $t ** 3 : 3 * (6 / 29) ** 2 * ($t - 4 / 29);
        // D50 white point
        $x = 0.9642 * $inv($fx);
        $y = 1.0 * $inv($fy);
        $z = 0.8249 * $inv($fz);
        // Bradford-adapted D50 XYZ → linear sRGB (D65)
        $r = 3.1338561 * $x - 1.6168667 * $y - 0.4906146 * $z;
        $g = -0.9787684 * $x + 1.9161415 * $y + 0.0334540 * $z;
        $bl = 0.0719453 * $x - 0.2289914 * $y + 1.4052427 * $z;

        return chr(self::gamma($r)) . chr(self::gamma($g)) . chr(self::gamma($bl));
    }

    private static function gamma(float $c): int
    {
        $c = $c <= 0.0031308 ? 12.92 * $c : 1.055 * ($c ** (1 / 2.4)) - 0.055;

        return (int) max(0, min(255, round($c * 255)));
    }

    /** @return array<int, string> */
    private static function buildMul(): array
    {
        $t = [];
        for ($a = 0; $a < 256; $a++) {
            for ($b = 0; $b < 256; $b++) {
                $t[($a << 8) | $b] = chr(intdiv($a * $b + 127, 255));
            }
        }

        return $t;
    }
}
