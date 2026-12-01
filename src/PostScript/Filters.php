<?php

declare(strict_types=1);

namespace Epskit\PostScript;

use Epskit\Codec\Ascii85;
use Epskit\Codec\Lzw;
use Epskit\EpskitException;

/**
 * The filter operator's filters (PLRM 3.8.4 and 3.13). Decoding filters read their source up to their
 * end-of-data marker on first use; DCTDecode only delimits the JPEG stream (it is passed through to PDF,
 * never decoded). Encoding filters are accepted on writable files and pass data through unchanged.
 */
final class Filters
{
    private const HEX = '0123456789abcdefABCDEF';

    /**
     * @param array{int, string}|null $subFile EODCount and EODString given as operands of SubFileDecode
     */
    public static function create(Interpreter $vm, mixed $source, string $name, ?PsDict $params, ?array $subFile = null): PsFile
    {
        if (str_ends_with($name, 'Encode')) {
            if (!$source instanceof PsFile || !$source->isWritable()) {
                throw new PsError('typecheck');
            }

            return new PsFile($name, null, null, static fn (string $s) => $source->write($s));
        }
        $p = static fn (string $key, mixed $default = null): mixed => $params?->vals[$key] ?? $default;

        switch ($name) {
            case 'ASCIIHexDecode':
                return self::lazy($vm, $source, $name, static function (string $data, int $pos): array {
                    $end = strpos($data, '>', $pos);
                    $stop = $end === false ? strlen($data) : $end;
                    $hex = preg_replace('/[^0-9A-Fa-f]+/', '', substr($data, $pos, $stop - $pos)) ?? '';
                    if (strlen($hex) % 2 === 1) {
                        $hex .= '0';
                    }

                    return [(string) hex2bin($hex), $end === false ? $stop : $end + 1];
                });
            case 'ASCII85Decode':
                return self::lazy($vm, $source, $name, static function (string $data, int $pos): array {
                    try {
                        $out = Ascii85::decode($data, $pos, $end);
                    } catch (EpskitException $e) {
                        throw new PsError('ioerror', $e->getMessage());
                    }

                    return [$out, $end];
                });
            case 'RunLengthDecode':
                return self::lazy($vm, $source, $name, static function (string $data, int $pos) use ($vm): array {
                    $len = strlen($data);
                    $cap = self::outputBudget($vm);
                    $out = '';
                    while ($pos < $len) {
                        $n = ord($data[$pos++]);
                        if ($n === 128) {
                            break;
                        }
                        if ($n < 128) {
                            $out .= substr($data, $pos, $n + 1);
                            $pos += $n + 1;
                        } else {
                            $out .= str_repeat($data[$pos] ?? "\0", 257 - $n);
                            $pos++;
                        }
                        if (strlen($out) > $cap) {
                            throw new PsError('limitcheck', 'RunLengthDecode output larger than the memory left');
                        }
                    }

                    return [$out, min($pos, $len)];
                });
            case 'LZWDecode':
                $early = $p('EarlyChange', 1) !== 0;

                return self::lazy($vm, $source, $name, static function (string $data, int $pos) use ($vm, $early, $params): array {
                    try {
                        $out = Lzw::decode($data, $early, min(256 * 1024 * 1024, self::outputBudget($vm)), $pos, $end);
                    } catch (EpskitException $e) {
                        throw new PsError('ioerror', $e->getMessage());
                    }

                    return [self::unpredict($out, $params), $end];
                });
            case 'FlateDecode':
                return self::lazy($vm, $source, $name, static function (string $data, int $pos) use ($vm, $params): array {
                    $ctx = inflate_init(ZLIB_ENCODING_DEFLATE);
                    $out = '';
                    $len = strlen($data);
                    $p = $pos;
                    $cap = self::outputBudget($vm);
                    while ($p < $len) {
                        $chunk = substr($data, $p, 8192); // at most ~8 MB of output per step
                        $part = @inflate_add($ctx, $chunk, ZLIB_SYNC_FLUSH);
                        if ($part === false) {
                            throw new PsError('ioerror', 'bad Flate data');
                        }
                        $out .= $part;
                        if (strlen($out) > $cap) {
                            throw new PsError('limitcheck', 'FlateDecode output larger than the memory left');
                        }
                        $p += strlen($chunk);
                        if (inflate_get_status($ctx) === ZLIB_STREAM_END) {
                            break;
                        }
                    }

                    return [self::unpredict($out, $params), $pos + inflate_get_read_len($ctx)];
                });
            case 'SubFileDecode':
                [$count, $eod] = $subFile ?? [(int) $p('EODCount', 0), self::text($p('EODString', ''))];

                return self::lazy($vm, $source, $name, static function (string $data, int $pos) use ($count, $eod): array {
                    if ($eod === '') {
                        if ($count <= 0) {
                            return [(string) substr($data, $pos), strlen($data)];
                        }

                        return [(string) substr($data, $pos, $count), min(strlen($data), $pos + $count)];
                    }
                    $search = $pos;
                    for ($k = 0; $k <= $count; $k++) {
                        $hit = strpos($data, $eod, $search);
                        if ($hit === false) {
                            return [(string) substr($data, $pos), strlen($data)];
                        }
                        if ($k === $count) {
                            return [substr($data, $pos, $hit - $pos), $hit + strlen($eod)];
                        }
                        $search = $hit + strlen($eod);
                    }

                    return ['', $pos];
                });
            case 'ReusableStreamDecode':
                [$data, $pos, $advance] = self::sourceData($vm, $source);
                $content = (string) substr($data, $pos);
                $advance(strlen($data));
                $inner = $p('Filter');
                if ($inner !== null) {
                    $filters = $inner instanceof PsArray ? $inner->items() : [$inner];
                    $parms = $p('DecodeParms');
                    $parmsList = $parms instanceof PsArray ? $parms->items() : array_fill(0, count($filters), $parms);
                    foreach ($filters as $i => $f) {
                        $pp = $parmsList[$i] ?? null;
                        $sub = self::create($vm, PsFile::fromString($content), self::text($f), $pp instanceof PsDict ? $pp : null);
                        $sub->ensure();
                        $content = $sub->jpeg ?? $sub->data;
                    }
                }
                $file = PsFile::fromString($content, $name);

                return $file;
            case 'DCTDecode':
                return self::dct($vm, $source);
            case 'NullEncode':
                break;
        }
        throw new PsError('undefined', 'unsupported filter ' . $name);
    }

    /**
     * A decoding filter that consumes its source on first read.
     *
     * @param \Closure(string, int): array{string, int} $decode data, start → decoded bytes, end position
     */
    /**
     * Bytes a decoder may still produce: half of what is left of the interpreter's memory budget and of
     * memory_limit. A few kilobytes of Flate or RunLength data can expand to gigabytes (a decompression
     * bomb); past this the filter fails with limitcheck instead of exhausting PHP's memory.
     */
    public static function outputBudget(Interpreter $vm): int
    {
        $left = $vm->limits->memoryBytes - memory_get_usage();
        $php = Limits::memoryLeft();
        if ($php !== null) {
            $left = min($left, (int) ($php * 0.8));
        }

        return max(1 << 20, intdiv($left, 2));
    }

    private static function lazy(Interpreter $vm, mixed $source, string $name, \Closure $decode): PsFile
    {
        return new PsFile($name, static function () use ($vm, $source, $decode): string {
            [$data, $pos, $advance] = self::sourceData($vm, $source);
            [$out, $end] = $decode($data, $pos);
            $advance($end);

            return $out;
        });
    }

    /**
     * The bytes available from a data source and a callback to report how far they were consumed.
     *
     * @return array{string, int, \Closure(int): void}
     */
    public static function sourceData(Interpreter $vm, mixed $source): array
    {
        if ($source instanceof PsFile) {
            $source->ensure();
            if ($source->closed) {
                return ['', 0, static function (int $p): void {
                }];
            }

            return [$source->data, $source->pos, static function (int $p) use ($source): void {
                $source->pos = $p;
            }];
        }
        if ($source instanceof PsString) {
            return [$source->value(), 0, static function (int $p): void {
            }];
        }
        if ($source instanceof PsArray) {
            $parts = '';
            for ($i = 0; $i < 1_000_000; $i++) {
                $vm->callProc($source);
                $s = $vm->pop();
                if (!$s instanceof PsString) {
                    throw new PsError('typecheck');
                }
                if ($s->len === 0) {
                    break;
                }
                $parts .= $s->value();
                if (strlen($parts) > $vm->limits->stringLength * 4) {
                    throw new PsError('limitcheck');
                }
            }

            return [$parts, 0, static function (int $p): void {
            }];
        }
        throw new PsError('typecheck');
    }

    /** DCTDecode: on first use, delimits the JPEG stream in the source (kept in $jpeg, never decoded). */
    private static function dct(Interpreter $vm, mixed $source): PsFile
    {
        $f = null;
        $f = new PsFile('DCTDecode', static function () use ($vm, $source, &$f): string {
            [$data, $pos, $advance] = self::sourceData($vm, $source);
            $end = self::jpegEnd($data, $pos);
            $f->jpeg = substr($data, $pos, $end - $pos);
            $advance($end);

            return '';
        });

        return $f;
    }

    /** Position just after the EOI marker of the JPEG stream starting at $pos (or the end of data). */
    public static function jpegEnd(string $data, int $pos): int
    {
        $len = strlen($data);
        $p = $pos + 2;
        while ($p + 4 <= $len) {
            if ($data[$p] !== "\xFF") {
                $p++;
                continue;
            }
            $m = ord($data[$p + 1]);
            if ($m === 0xFF) {
                $p++;
                continue;
            }
            if ($m === 0xD9) {
                return $p + 2;
            }
            if ($m === 0x01 || ($m >= 0xD0 && $m <= 0xD7)) {
                $p += 2;
                continue;
            }
            $segLen = unpack('n', $data, $p + 2)[1];
            $p += 2 + $segLen;
            if ($m === 0xDA) {
                // entropy-coded data: skip to the next marker that is not a stuffed byte or a restart
                while ($p + 1 < $len) {
                    $q = strpos($data, "\xFF", $p);
                    if ($q === false || $q + 1 >= $len) {
                        return $len;
                    }
                    $n = ord($data[$q + 1]);
                    if ($n === 0x00 || ($n >= 0xD0 && $n <= 0xD7) || $n === 0xFF) {
                        $p = $q + ($n === 0xFF ? 1 : 2);
                        continue;
                    }
                    $p = $q;
                    break;
                }
            }
        }

        return $len;
    }

    /** Undoes TIFF (2) and PNG (10-15) predictors given in DecodeParms. */
    public static function unpredict(string $data, ?PsDict $params): string
    {
        $predictor = $params?->vals['Predictor'] ?? 1;
        if (!is_int($predictor) || $predictor <= 1) {
            return $data;
        }
        $colors = (int) ($params->vals['Colors'] ?? 1);
        $bpc = (int) ($params->vals['BitsPerComponent'] ?? 8);
        $columns = (int) ($params->vals['Columns'] ?? 1);
        $bpp = max(1, intdiv($colors * $bpc + 7, 8));
        $rowBytes = intdiv($colors * $bpc * $columns + 7, 8);
        if ($predictor === 2) {
            if ($bpc !== 8) {
                return $data;
            }
            $out = $data;
            $rows = intdiv(strlen($data), $rowBytes);
            for ($y = 0; $y < $rows; $y++) {
                for ($x = $bpp; $x < $rowBytes; $x++) {
                    $i = $y * $rowBytes + $x;
                    $out[$i] = chr((ord($out[$i]) + ord($out[$i - $bpp])) & 0xFF);
                }
            }

            return $out;
        }
        // PNG: each row starts with a filter-type byte
        $out = '';
        $prev = str_repeat("\0", $rowBytes);
        $len = strlen($data);
        for ($p = 0; $p + 1 + $rowBytes <= $len; $p += 1 + $rowBytes) {
            $type = ord($data[$p]);
            $row = substr($data, $p + 1, $rowBytes);
            for ($x = 0; $x < $rowBytes; $x++) {
                $a = $x >= $bpp ? ord($row[$x - $bpp]) : 0;
                $b = ord($prev[$x]);
                $c = $x >= $bpp ? ord($prev[$x - $bpp]) : 0;
                $v = ord($row[$x]);
                $v += match ($type) {
                    1 => $a,
                    2 => $b,
                    3 => intdiv($a + $b, 2),
                    4 => self::paeth($a, $b, $c),
                    default => 0,
                };
                $row[$x] = chr($v & 0xFF);
            }
            $out .= $row;
            $prev = $row;
        }

        return $out;
    }

    private static function paeth(int $a, int $b, int $c): int
    {
        $p = $a + $b - $c;
        $pa = abs($p - $a);
        $pb = abs($p - $b);
        $pc = abs($p - $c);

        return $pa <= $pb && $pa <= $pc ? $a : ($pb <= $pc ? $b : $c);
    }

    private static function text(mixed $v): string
    {
        return $v instanceof PsName ? $v->name : ($v instanceof PsString ? $v->value() : '');
    }

    /**
     * eexec decryption (Adobe Type 1 Font Format): r = 55665, c1 = 52845, c2 = 22719; the first four plaintext
     * bytes are discarded. Hexadecimal input is detected from the first four characters.
     *
     * @return array{string, \Closure(int): int} plaintext and a map from plaintext position to source position
     */
    public static function eexecDecrypt(string $data, int $start, int $maxBytes = 8 * 1024 * 1024): array
    {
        $len = strlen($data);
        $p = $start + strspn($data, Scanner::WHITE, $start);
        $hex = strspn($data, self::HEX, $p, 4) === 4;
        $r = 55665;
        $plain = '';
        if (!$hex) {
            $end = min($len, $p + $maxBytes);
            for ($i = $p; $i < $end; $i++) {
                $c = ord($data[$i]);
                $plain .= chr($c ^ ($r >> 8));
                $r = (($c + $r) * 52845 + 22719) & 0xFFFF;
            }
            $base = $p;

            return [substr($plain, 4), static fn (int $plainPos): int => min($len, $base + 4 + $plainPos)];
        }
        // Hexadecimal: remember where each cipher byte ends in the source.
        $ends = [];
        $digits = '';
        $q = $p;
        while ($q < $len && count($ends) < $maxBytes) {
            $q += strspn($data, Scanner::WHITE, $q);
            $run = strspn($data, self::HEX, $q);
            if ($run === 0) {
                break;
            }
            for ($k = 0; $k < $run; $k++) {
                $digits .= $data[$q + $k];
                if (strlen($digits) === 2) {
                    $c = hexdec($digits);
                    $digits = '';
                    $plain .= chr($c ^ ($r >> 8));
                    $r = (($c + $r) * 52845 + 22719) & 0xFFFF;
                    $ends[] = $q + $k + 1;
                }
            }
            $q += $run;
        }

        return [substr($plain, 4), static fn (int $plainPos): int => $ends[min(count($ends) - 1, $plainPos + 3)] ?? $q];
    }
}
