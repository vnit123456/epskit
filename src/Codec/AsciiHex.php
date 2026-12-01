<?php

declare(strict_types=1);

namespace Epskit\Codec;

use Epskit\EpskitException;

/**
 * Hexadecimal data as read by PostScript's readhexstring: pairs of hex digits, white-space ignored.
 */
final class AsciiHex
{
    /**
     * Reads exactly $count bytes of hex data starting at $offset, skipping white-space.
     *
     * @throws EpskitException when a non-hex character or the end of data comes before $count bytes
     */
    public static function decodeCount(string $data, int $offset, int $count): string
    {
        $need = $count * 2;
        $window = $need + intdiv($need, 32) + 256; // room for line breaks
        $hex = '';
        $pos = $offset;
        $len = strlen($data);
        while (strlen($hex) < $need && $pos < $len) {
            $part = substr($data, $pos, $window);
            $pos += strlen($part);
            $hex .= preg_replace('/[\x00\t\n\x0C\r ]+/', '', $part) ?? '';
            $window = max(4096, ($need - strlen($hex)) * 2);
        }
        $valid = strspn($hex, '0123456789abcdefABCDEF', 0, $need);
        if ($valid < $need) {
            throw new EpskitException(sprintf('Hex data ends early: %d of %d bytes', intdiv($valid, 2), $count));
        }

        return (string) hex2bin(substr($hex, 0, $need));
    }
}
