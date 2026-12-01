<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * Sample-level helpers for image data: interleaving separate component planes and changing bit depth.
 * Rows are always padded to whole bytes, as in PostScript and PDF.
 */
final class ImageSamples
{
    /**
     * Interleaves one plane per component (MultipleDataSources) into pixel-interleaved rows.
     *
     * @param list<string> $planes
     */
    public static function interleave(array $planes, int $w, int $h, int $bpc): string
    {
        $n = count($planes);
        $planeRow = intdiv($w * $bpc + 7, 8);
        $rows = [];
        for ($y = 0; $y < $h; $y++) {
            if ($bpc === 8) {
                $cols = [];
                foreach ($planes as $p) {
                    $cols[] = str_split(substr($p, $y * $planeRow, $planeRow));
                }
                $rows[] = implode('', array_map(static fn (string ...$px): string => implode('', $px), ...$cols));
                continue;
            }
            $samples = [];
            foreach ($planes as $c => $p) {
                $samples[$c] = self::unpack(substr($p, $y * $planeRow, $planeRow), $bpc, $w);
            }
            $mixed = [];
            for ($x = 0; $x < $w; $x++) {
                for ($c = 0; $c < $n; $c++) {
                    $mixed[] = $samples[$c][$x];
                }
            }
            $rows[] = self::pack($mixed, $bpc, $w * $n);
        }

        return implode('', $rows);
    }

    /** Converts rows of $bpc-bit samples to 8-bit samples (keeping the most significant bits). */
    public static function to8(string $data, int $samplesPerRow, int $h, int $bpc): string
    {
        $rowBytes = intdiv($samplesPerRow * $bpc + 7, 8);
        $out = '';
        $shift = $bpc - 8;
        for ($y = 0; $y < $h; $y++) {
            $vals = self::unpack(substr($data, $y * $rowBytes, $rowBytes), $bpc, $samplesPerRow);
            $out .= pack('C*', ...array_map(static fn (int $v): int => $shift >= 0 ? $v >> $shift : $v << -$shift, $vals));
        }

        return $out;
    }

    /** @return list<int> */
    public static function unpack(string $row, int $bpc, int $count): array
    {
        if ($bpc === 8) {
            return array_values(unpack('C*', str_pad($row, $count, "\0")) ?: []);
        }
        if ($bpc === 16) {
            return array_values(unpack('n*', str_pad($row, $count * 2, "\0")) ?: []);
        }
        $out = [];
        $bitPos = 0;
        $mask = (1 << $bpc) - 1;
        for ($i = 0; $i < $count; $i++) {
            $v = 0;
            for ($b = 0; $b < $bpc; $b++, $bitPos++) {
                $byte = ord($row[$bitPos >> 3] ?? "\0");
                $v = ($v << 1) | (($byte >> (7 - ($bitPos & 7))) & 1);
            }
            $out[] = $v & $mask;
        }

        return $out;
    }

    /** @param list<int> $vals */
    public static function pack(array $vals, int $bpc, int $count): string
    {
        if ($bpc === 8) {
            return pack('C*', ...$vals);
        }
        if ($bpc === 16) {
            return pack('n*', ...$vals);
        }
        $bytes = array_fill(0, intdiv($count * $bpc + 7, 8), 0);
        $bitPos = 0;
        foreach ($vals as $v) {
            for ($b = $bpc - 1; $b >= 0; $b--, $bitPos++) {
                if (($v >> $b) & 1) {
                    $bytes[$bitPos >> 3] |= 1 << (7 - ($bitPos & 7));
                }
            }
        }

        return pack('C*', ...$bytes);
    }
}
