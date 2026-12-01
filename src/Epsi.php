<?php

declare(strict_types=1);

namespace Epskit;

use Epskit\Image\Raster;

/**
 * Device-independent "EPSI" preview (EPSF 3.0): a grayscale bitmap in hexadecimal comment lines
 *
 *   %%BeginPreview: <width> <height> <depth> <lines>
 *   % 00FF...
 *   %%EndPreview
 *
 * Rows are padded to whole bytes, the first row is the top of the image, and the value 0 means white.
 */
final class Epsi
{
    private function __construct(
        public readonly int $width,
        public readonly int $height,
        public readonly int $depth,
        private readonly string $hexBlock,
    ) {
    }

    public static function fromPostScript(string $postScript): ?self
    {
        if (preg_match('/%%BeginPreview:[ \t]*(\d+)[ \t]+(\d+)[ \t]+(\d+)(?:[ \t]+(\d+))?/', $postScript, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $start = $m[0][1] + strlen($m[0][0]);
        $end = strpos($postScript, '%%EndPreview', $start);
        $block = substr($postScript, $start, $end === false ? 0 : $end - $start);

        return new self((int) $m[1][0], (int) $m[2][0], (int) $m[3][0], $block);
    }

    /** @throws EpskitException on unsupported depth or damaged data */
    public function raster(int $maxPixels = 50_000_000): Raster
    {
        if (!in_array($this->depth, [1, 2, 4, 8], true)) {
            throw new EpskitException('EPSI: unsupported depth ' . $this->depth);
        }
        if ($this->width <= 0 || $this->height <= 0 || $this->width * $this->height > $maxPixels) {
            throw new EpskitException('EPSI: invalid or too large preview size');
        }
        $hex = preg_replace('/[^0-9A-Fa-f]+/', '', $this->hexBlock) ?? '';
        $rowBytes = intdiv($this->width * $this->depth + 7, 8);
        $need = $rowBytes * $this->height;
        if (strlen($hex) < $need * 2) {
            throw new EpskitException('EPSI: preview data is truncated');
        }
        $data = (string) hex2bin(substr($hex, 0, $need * 2));
        $max = (1 << $this->depth) - 1;
        $perByte = intdiv(8, $this->depth);
        $map = [];
        for ($b = 0; $b < 256; $b++) {
            $s = '';
            for ($k = 0; $k < $perByte; $k++) {
                $v = ($b >> (8 - $this->depth * ($k + 1))) & $max;
                $s .= chr(255 - intdiv($v * 255, $max)); // 0 = white
            }
            $map[chr($b)] = $s;
        }
        $rows = [];
        for ($y = 0; $y < $this->height; $y++) {
            $rows[] = substr(strtr(substr($data, $y * $rowBytes, $rowBytes), $map), 0, $this->width);
        }

        return new Raster($this->width, $this->height, Raster::GRAY, implode('', $rows));
    }
}
