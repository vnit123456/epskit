<?php

declare(strict_types=1);

namespace Epskit\Image;

use Epskit\Codec\Lzw;
use Epskit\Codec\PackBits;
use Epskit\EpskitException;

/**
 * Baseline TIFF 6.0 reader for EPS preview images: first IFD only, strips (no tiles), chunky planar
 * configuration, compression none / LZW (with horizontal predictor) / PackBits, 1-16 bits per sample,
 * photometric WhiteIsZero, BlackIsZero, RGB, palette and CMYK, with an optional alpha extra sample.
 */
final class TiffReader
{
    private const TYPE_SIZE = [1 => 1, 2 => 1, 3 => 2, 4 => 4, 5 => 8, 6 => 1, 7 => 1, 8 => 2, 9 => 4, 10 => 8, 11 => 4, 12 => 8];
    private const MAX_VALUES = 1 << 20;

    /**
     * @return array{width: int, height: int, bitsPerSample: int, samplesPerPixel: int, compression: int, photometric: int|null}
     * @throws EpskitException when the header is invalid
     */
    public static function info(string $tiff): array
    {
        $tags = self::tags($tiff);

        return [
            'width' => $tags[256][0] ?? 0,
            'height' => $tags[257][0] ?? 0,
            'bitsPerSample' => $tags[258][0] ?? 1,
            'samplesPerPixel' => $tags[277][0] ?? 1,
            'compression' => $tags[259][0] ?? 1,
            'photometric' => $tags[262][0] ?? null,
        ];
    }

    /** @throws EpskitException when the TIFF is invalid or uses an unsupported feature */
    public static function read(string $tiff, int $maxPixels = 50_000_000): Raster
    {
        $tags = self::tags($tiff);
        $get = static fn (int $tag, ?int $default = null): ?int => $tags[$tag][0] ?? $default;

        $width = $get(256) ?? throw new EpskitException('TIFF: missing ImageWidth');
        $height = $get(257) ?? throw new EpskitException('TIFF: missing ImageLength');
        if ($width <= 0 || $height <= 0) {
            throw new EpskitException('TIFF: invalid image size');
        }
        if ($width * $height > $maxPixels) {
            throw new EpskitException(sprintf('TIFF: %dx%d exceeds the pixel limit', $width, $height));
        }
        if (isset($tags[322])) {
            throw new EpskitException('TIFF: tiled images are not supported');
        }
        $spp = $get(277, 1);
        $bpsList = $tags[258] ?? [1];
        $bits = $bpsList[0];
        foreach ($bpsList as $b) {
            if ($b !== $bits) {
                throw new EpskitException('TIFF: mixed bits per sample are not supported');
            }
        }
        if (!in_array($bits, [1, 2, 4, 8, 16], true)) {
            throw new EpskitException('TIFF: unsupported bits per sample: ' . $bits);
        }
        if ($spp > 1 && $get(284, 1) !== 1) {
            throw new EpskitException('TIFF: planar configuration 2 is not supported');
        }
        if ($bits < 8 && $spp > 1) {
            throw new EpskitException('TIFF: sub-byte samples with several channels are not supported');
        }
        $photometric = $get(262) ?? ($spp >= 3 ? 2 : 1);
        $compression = $get(259, 1);
        $predictor = $get(317, 1);
        $rowsPerStrip = min($get(278, $height), $height);
        if ($rowsPerStrip <= 0) {
            $rowsPerStrip = $height;
        }
        $offsets = $tags[273] ?? throw new EpskitException('TIFF: missing StripOffsets');
        $counts = $tags[279] ?? [];

        $rowBytes = intdiv($width * $spp * $bits + 7, 8);
        $len = strlen($tiff);
        $data = '';
        foreach ($offsets as $i => $offset) {
            $stripRows = min($rowsPerStrip, $height - $i * $rowsPerStrip);
            if ($stripRows <= 0) {
                break;
            }
            $stripExpected = $stripRows * $rowBytes;
            $count = $counts[$i] ?? ($compression === 1 ? $stripExpected : $len - $offset);
            if ($offset < 0 || $offset >= $len) {
                throw new EpskitException('TIFF: strip offset outside the file');
            }
            $slice = substr($tiff, $offset, $count);
            $decoded = match ($compression) {
                1 => $slice,
                5 => Lzw::decode($slice, true, $stripExpected + $rowBytes),
                32773 => PackBits::decode($slice, $stripExpected),
                default => throw new EpskitException('TIFF: unsupported compression ' . $compression),
            };
            if (strlen($decoded) < $stripExpected) {
                throw new EpskitException('TIFF: strip data is truncated');
            }
            $data .= substr($decoded, 0, $stripExpected);
        }
        if (strlen($data) < $rowBytes * $height) {
            throw new EpskitException('TIFF: image data is truncated');
        }

        if ($predictor === 2) {
            if ($bits !== 8) {
                throw new EpskitException('TIFF: horizontal predictor needs 8-bit samples');
            }
            $data = self::undoPredictor($data, $rowBytes, $height, $spp);
        } elseif ($predictor !== 1) {
            throw new EpskitException('TIFF: unsupported predictor ' . $predictor);
        }

        // Normalise samples to 8 bits.
        if ($bits === 16) {
            $words = unpack(($tags['le'][0] === 1 ? 'v' : 'n') . '*', $data);
            $data = pack('C*', ...array_map(static fn (int $w): int => $w >> 8, $words));
        } elseif ($bits < 8) {
            $data = self::expandBits($data, $width, $height, $rowBytes, $bits, $photometric !== 3);
        }

        $base = match ($photometric) {
            0, 1, 3 => 1,
            2 => 3,
            5 => 4,
            default => throw new EpskitException('TIFF: unsupported photometric interpretation ' . $photometric),
        };
        if ($photometric === 5 && ($get(332, 1) !== 1 || $spp < 4)) {
            throw new EpskitException('TIFF: only CMYK separated images are supported');
        }
        if ($spp < $base) {
            throw new EpskitException('TIFF: too few samples per pixel for the photometric interpretation');
        }
        $extraKind = ($tags[338] ?? [0])[0];
        $hasAlpha = $spp > $base && in_array($extraKind, [1, 2], true);
        $premultiplied = $hasAlpha && $extraKind === 1;

        // Split color and alpha channels when needed.
        $pixelCount = $width * $height;
        $color = $data;
        $alpha = null;
        if ($spp !== $base) {
            $colorParts = [];
            $alphaParts = [];
            for ($p = 0, $o = 0; $p < $pixelCount; $p++, $o += $spp) {
                $colorParts[] = substr($data, $o, $base);
                if ($hasAlpha) {
                    $alphaParts[] = $data[$o + $base];
                }
            }
            $color = implode('', $colorParts);
            $alpha = $hasAlpha ? implode('', $alphaParts) : null;
        } else {
            $color = substr($data, 0, $pixelCount * $base);
        }

        if ($photometric === 0) {
            $color = ~$color; // WhiteIsZero
        }
        $model = match ($photometric) {
            0, 1 => Raster::GRAY,
            2 => Raster::RGB,
            5 => Raster::CMYK,
            3 => Raster::RGB,
        };
        if ($photometric === 3) {
            $color = self::applyPalette($color, $tags[320] ?? throw new EpskitException('TIFF: palette image without ColorMap'), $bits);
        }
        if ($alpha === null) {
            return new Raster($width, $height, $model, $color);
        }
        if ($model === Raster::CMYK) {
            $color = ColorConvert::cmykToRgb($color);
            $model = Raster::RGB;
        }
        $n = $model === Raster::GRAY ? 1 : 3;
        $parts = [];
        for ($p = 0; $p < $pixelCount; $p++) {
            $a = ord($alpha[$p]);
            $c = substr($color, $p * $n, $n);
            if ($premultiplied && $a > 0 && $a < 255) {
                $c = implode('', array_map(static fn (string $ch): string => chr(min(255, intdiv(ord($ch) * 255 + intdiv($a, 2), $a))), str_split($c)));
            }
            $parts[] = $c . $alpha[$p];
        }

        return new Raster($width, $height, $n === 1 ? Raster::GRAY_ALPHA : Raster::RGBA, implode('', $parts));
    }

    /**
     * Parses the first IFD. Values are lists of integers; the special key 'le' holds [1] for little-endian.
     *
     * @return array<int|string, list<int>>
     */
    private static function tags(string $tiff): array
    {
        $len = strlen($tiff);
        if ($len < 8) {
            throw new EpskitException('TIFF: data too short');
        }
        $order = substr($tiff, 0, 2);
        if ($order !== 'II' && $order !== 'MM') {
            throw new EpskitException('TIFF: bad byte-order mark');
        }
        $le = $order === 'II';
        $u16 = $le ? 'v' : 'n';
        $u32 = $le ? 'V' : 'N';
        if (unpack($u16, $tiff, 2)[1] !== 42) {
            throw new EpskitException('TIFF: bad version number');
        }
        $ifd = unpack($u32, $tiff, 4)[1];
        if ($ifd < 8 || $ifd + 2 > $len) {
            throw new EpskitException('TIFF: IFD offset outside the file');
        }
        $n = unpack($u16, $tiff, $ifd)[1];
        if ($ifd + 2 + $n * 12 > $len) {
            throw new EpskitException('TIFF: IFD is truncated');
        }
        $tags = ['le' => [$le ? 1 : 0]];
        for ($i = 0; $i < $n; $i++) {
            $e = $ifd + 2 + $i * 12;
            $h = unpack($u16 . 'tag/' . $u16 . 'type/' . $u32 . 'count', $tiff, $e);
            $size = self::TYPE_SIZE[$h['type']] ?? 0;
            if ($size === 0 || $h['count'] === 0 || $h['count'] > self::MAX_VALUES) {
                continue;
            }
            $total = $size * $h['count'];
            $at = $total <= 4 ? $e + 8 : unpack($u32, $tiff, $e + 8)[1];
            if ($at + $total > $len) {
                continue;
            }
            $raw = substr($tiff, $at, $total);
            $values = match ($h['type']) {
                1, 2, 7 => unpack('C*', $raw),
                3 => unpack($u16 . '*', $raw),
                4 => unpack($u32 . '*', $raw),
                default => null,
            };
            if ($values !== null && $values !== false) {
                $tags[$h['tag']] = array_values($values);
            }
        }

        return $tags;
    }

    private static function undoPredictor(string $data, int $rowBytes, int $height, int $spp): string
    {
        for ($y = 0; $y < $height; $y++) {
            $base = $y * $rowBytes;
            for ($x = $spp; $x < $rowBytes; $x++) {
                $data[$base + $x] = chr((ord($data[$base + $x]) + ord($data[$base + $x - $spp])) & 0xFF);
            }
        }

        return $data;
    }

    /** Expands 1/2/4-bit single-channel rows to one byte per pixel (scaled to 0-255 unless $scale is false). */
    private static function expandBits(string $data, int $width, int $height, int $rowBytes, int $bits, bool $scale): string
    {
        $perByte = intdiv(8, $bits);
        $max = (1 << $bits) - 1;
        $map = [];
        for ($b = 0; $b < 256; $b++) {
            $s = '';
            for ($k = 0; $k < $perByte; $k++) {
                $v = ($b >> (8 - $bits * ($k + 1))) & $max;
                $s .= chr($scale ? intdiv($v * 255, $max) : $v);
            }
            $map[chr($b)] = $s;
        }
        $rows = [];
        for ($y = 0; $y < $height; $y++) {
            $rows[] = substr(strtr(substr($data, $y * $rowBytes, $rowBytes), $map), 0, $width);
        }

        return implode('', $rows);
    }

    /** @param list<int> $colorMap 3 × 2^bits 16-bit entries (all reds, then greens, then blues) */
    private static function applyPalette(string $indices, array $colorMap, int $bits): string
    {
        $size = 1 << min($bits, 8);
        if (count($colorMap) < 3 * $size) {
            throw new EpskitException('TIFF: ColorMap is too short');
        }
        $lut = [];
        for ($i = 0; $i < $size; $i++) {
            $lut[chr($i)] = chr($colorMap[$i] >> 8) . chr($colorMap[$size + $i] >> 8) . chr($colorMap[2 * $size + $i] >> 8);
        }

        return strtr($indices, $lut);
    }
}
