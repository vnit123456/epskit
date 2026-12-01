<?php

declare(strict_types=1);

namespace Epskit\Image;

/**
 * Minimal PNG encoder (8 bits per channel, no interlace) using zlib.
 */
final class PngWriter
{
    private const COLOR_TYPE = [
        Raster::GRAY => 0, Raster::RGB => 2, Raster::GRAY_ALPHA => 4, Raster::RGBA => 6,
    ];

    /**
     * @param int|null $dpi optional resolution written as a pHYs chunk
     */
    public static function write(Raster $raster, int $level = 6, ?int $dpi = null): string
    {
        $r = $raster->toDisplay();
        $rowBytes = $r->width * $r->channels();
        // Filter type 0 (None) on every row.
        $raw = "\0" . implode("\0", str_split($r->pixels, $rowBytes));

        $png = "\x89PNG\r\n\x1A\n";
        $png .= self::chunk('IHDR', pack('NNCCCCC', $r->width, $r->height, 8, self::COLOR_TYPE[$r->colorModel], 0, 0, 0));
        if ($dpi !== null && $dpi > 0) {
            $ppm = (int) round($dpi / 0.0254);
            $png .= self::chunk('pHYs', pack('NNC', $ppm, $ppm, 1));
        }
        $png .= self::chunk('IDAT', (string) gzcompress($raw, $level));
        $png .= self::chunk('IEND', '');

        return $png;
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }
}
