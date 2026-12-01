<?php

declare(strict_types=1);

namespace Epskit\Codec;

use Epskit\EpskitException;

/**
 * ASCII base-85 encoding (PostScript Language Reference, ASCII85Decode / ASCII85Encode filters).
 */
final class Ascii85
{
    /**
     * Decodes from $offset up to the "~>" end marker (or the end of the input).
     * White-space is ignored; "z" stands for four zero bytes.
     *
     * @param int|null $end receives the offset just after "~>" (or the input length when there is none)
     * @throws EpskitException on an invalid character or group
     */
    public static function decode(string $data, int $offset = 0, ?int &$end = null): string
    {
        $stop = strpos($data, '~>', $offset);
        $end = $stop === false ? strlen($data) : $stop + 2;
        $chunk = $stop === false ? substr($data, $offset) : substr($data, $offset, $stop - $offset);
        $chunk = preg_replace('/[\x00\t\n\x0C\r ]+/', '', $chunk) ?? '';
        if (str_starts_with($chunk, '<~')) {
            $chunk = substr($chunk, 2);
        }

        $len = strlen($chunk);
        $parts = [];
        $i = 0;
        while ($i < $len) {
            if ($chunk[$i] === 'z') {
                $parts[] = "\0\0\0\0";
                $i++;
                continue;
            }
            $group = substr($chunk, $i, 5);
            $n = strlen($group);
            if ($n === 1) {
                throw new EpskitException('ASCII85: final group has a single character');
            }
            if (strpos($group, 'z') !== false) {
                throw new EpskitException('ASCII85: "z" inside a group');
            }
            if ($n < 5) {
                $group .= str_repeat('u', 5 - $n);
            }
            $value = 0;
            for ($k = 0; $k < 5; $k++) {
                $c = ord($group[$k]) - 33;
                if ($c < 0 || $c > 84) {
                    throw new EpskitException(sprintf('ASCII85: invalid character 0x%02X', ord($group[$k])));
                }
                $value = $value * 85 + $c;
            }
            if ($value > 0xFFFFFFFF) {
                throw new EpskitException('ASCII85: group value out of range');
            }
            $bytes = pack('N', $value);
            $parts[] = $n < 5 ? substr($bytes, 0, $n - 1) : $bytes;
            $i += $n;
        }

        return implode('', $parts);
    }

    /** Encodes to ASCII85 with lines of at most $lineLength characters, terminated by "~>". */
    public static function encode(string $data, int $lineLength = 75): string
    {
        $out = '';
        $len = strlen($data);
        for ($i = 0; $i < $len; $i += 4) {
            $chunk = substr($data, $i, 4);
            $n = strlen($chunk);
            $value = unpack('N', str_pad($chunk, 4, "\0"))[1];
            if ($n === 4 && $value === 0) {
                $out .= 'z';
                continue;
            }
            $group = '';
            for ($k = 4; $k >= 0; $k--) {
                $group .= chr(intdiv($value, 85 ** $k) % 85 + 33);
            }
            $out .= substr($group, 0, $n + 1);
        }
        if ($lineLength > 0 && $out !== '') {
            $out = rtrim(chunk_split($out, $lineLength, "\n")) . "\n";
        }

        return $out . '~>';
    }
}
