<?php

declare(strict_types=1);

namespace Epskit\Codec;

use Epskit\EpskitException;

/**
 * LZW decoder in the MSB-first variant used by TIFF (compression 5) and by the PostScript / PDF
 * LZWDecode filter: 9- to 12-bit codes, 256 = clear table, 257 = end of data.
 */
final class Lzw
{
    /**
     * @param bool $earlyChange true for TIFF and the default of LZWDecode (code width grows one code early)
     * @param int $maxOutput stop with an error when the output would exceed this many bytes
     * @throws EpskitException on a corrupt code stream or when $maxOutput is exceeded
     */
    public static function decode(string $data, bool $earlyChange = true, int $maxOutput = PHP_INT_MAX, int $offset = 0, ?int &$end = null): string
    {
        $len = strlen($data);
        $early = $earlyChange ? 1 : 0;
        $out = [];
        $outLen = 0;
        $bitBuf = 0;
        $bitCount = 0;
        $pos = $offset;
        $end = $len;
        $width = 9;
        $table = [];
        for ($i = 0; $i < 256; $i++) {
            $table[$i] = chr($i);
        }
        $next = 258;
        $prev = null;

        while (true) {
            while ($bitCount < $width) {
                if ($pos >= $len) {
                    break 2; // ran out of data without EOD: accept what was decoded
                }
                $bitBuf = (($bitBuf << 8) | ord($data[$pos++])) & 0xFFFFFF;
                $bitCount += 8;
            }
            $code = ($bitBuf >> ($bitCount - $width)) & ((1 << $width) - 1);
            $bitCount -= $width;

            if ($code === 256) {
                $table = array_slice($table, 0, 256);
                $next = 258;
                $width = 9;
                $prev = null;
                continue;
            }
            if ($code === 257) {
                $end = $pos;
                break;
            }
            if ($prev === null) {
                if ($code > 255) {
                    throw new EpskitException('LZW: first code after a clear is not a literal');
                }
                $entry = $table[$code];
            } elseif (isset($table[$code])) {
                $entry = $table[$code];
                $table[$next++] = $prev . $entry[0];
            } elseif ($code === $next) {
                $entry = $prev . $prev[0];
                $table[$next++] = $entry;
            } else {
                throw new EpskitException('LZW: invalid code ' . $code);
            }
            $out[] = $entry;
            $outLen += strlen($entry);
            if ($outLen > $maxOutput) {
                throw new EpskitException('LZW: output larger than the allowed size');
            }
            $prev = $entry;
            if ($next + $early >= (1 << $width) && $width < 12) {
                $width++;
            }
        }

        return implode('', $out);
    }
}
