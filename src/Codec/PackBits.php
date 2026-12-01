<?php

declare(strict_types=1);

namespace Epskit\Codec;

use Epskit\EpskitException;

/**
 * PackBits run-length decoding (TIFF compression 32773; same scheme as PostScript RunLengthDecode
 * except that RunLengthDecode uses 128 as end-of-data).
 */
final class PackBits
{
    /**
     * Decodes until $expected bytes are produced or the input ends.
     *
     * @throws EpskitException when the input ends inside a run
     */
    public static function decode(string $data, int $expected): string
    {
        $out = '';
        $len = strlen($data);
        $i = 0;
        while ($i < $len && strlen($out) < $expected) {
            $n = ord($data[$i++]);
            if ($n < 128) {
                $count = $n + 1;
                if ($i + $count > $len) {
                    throw new EpskitException('PackBits: literal run past the end of data');
                }
                $out .= substr($data, $i, $count);
                $i += $count;
            } elseif ($n > 128) {
                if ($i >= $len) {
                    throw new EpskitException('PackBits: repeat run past the end of data');
                }
                $out .= str_repeat($data[$i++], 257 - $n);
            }
            // 128 is a no-op in PackBits
        }

        return strlen($out) > $expected ? substr($out, 0, $expected) : $out;
    }
}
