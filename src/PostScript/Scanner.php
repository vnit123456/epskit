<?php

declare(strict_types=1);

namespace Epskit\PostScript;

use Epskit\Codec\Ascii85;
use Epskit\EpskitException;

/**
 * The PostScript token scanner (PLRM section 3.2): comments, numbers (integer, real, radix), names
 * (literal, executable, immediately evaluated), strings with escapes, hexadecimal and ASCII85 strings,
 * procedures and the special delimiters [ ] << >>. Binary tokens are not supported.
 */
final class Scanner
{
    public const WHITE = " \t\r\n\x0C\0";
    private const DELIMS = " \t\r\n\x0C\0()<>[]{}/%";

    private static ?object $eof = null;

    /** Sentinel returned at end of file. */
    public static function eof(): object
    {
        return self::$eof ??= new \stdClass();
    }

    /**
     * Scans the next token of a file. Procedures are returned whole.
     *
     * @throws PsError syntaxerror on malformed input, undefined for an unknown //name
     */
    public static function next(Interpreter $vm, PsFile $f): mixed
    {
        $f->ensure();
        if ($f->closed) {
            return self::eof();
        }
        $data = $f->data;
        $len = strlen($data);
        $pos = $f->pos;
        $stack = [];
        try {
            while (true) {
                // white-space and comments
                while (true) {
                    $pos += strspn($data, self::WHITE, $pos);
                    if ($pos < $len && $data[$pos] === '%') {
                        $pos += strcspn($data, "\r\n", $pos);
                        continue;
                    }
                    break;
                }
                if ($pos >= $len) {
                    if ($stack !== []) {
                        throw new PsError('syntaxerror', 'unterminated procedure');
                    }
                    $f->pos = $pos;

                    return self::eof();
                }
                $c = $data[$pos];
                if ($c === '{') {
                    $stack[] = [];
                    $pos++;
                    continue;
                }
                if ($c === '}') {
                    if ($stack === []) {
                        throw new PsError('syntaxerror', 'unexpected }');
                    }
                    $pos++;
                    $proc = $vm->newProc(array_pop($stack));
                    if ($stack === []) {
                        $f->pos = $pos;

                        return $proc;
                    }
                    $stack[count($stack) - 1][] = $proc;
                    continue;
                }
                $obj = self::token($vm, $data, $len, $pos, $stack === []);
                if ($stack === []) {
                    $f->pos = $pos;

                    return $obj;
                }
                $stack[count($stack) - 1][] = $obj;
            }
        } catch (PsError $e) {
            $f->pos = min($len, $pos + 1);
            throw $e;
        }
    }

    /** Scans one token from a string; returns [object, rest] or null when the string holds no token. */
    public static function fromString(Interpreter $vm, string $s): ?array
    {
        $f = PsFile::fromString($s);
        $obj = self::next($vm, $f);
        if ($obj === self::eof()) {
            return null;
        }

        return [$obj, $f->pos];
    }

    /** One token other than { and }. */
    private static function token(Interpreter $vm, string $data, int $len, int &$pos, bool $topLevel): mixed
    {
        $c = $data[$pos];
        switch ($c) {
            case '(':
                return $vm->newString(self::literalString($data, $len, $pos));
            case '<':
                if (($data[$pos + 1] ?? '') === '<') {
                    $pos += 2;

                    return PsName::exe('<<');
                }
                if (($data[$pos + 1] ?? '') === '~') {
                    $end = strpos($data, '~>', $pos + 2);
                    if ($end === false) {
                        throw new PsError('syntaxerror', 'unterminated ASCII85 string');
                    }
                    try {
                        $s = Ascii85::decode(substr($data, $pos + 2, $end - $pos - 2) . '~>');
                    } catch (EpskitException) {
                        throw new PsError('syntaxerror', 'bad ASCII85 string');
                    }
                    $pos = $end + 2;

                    return $vm->newString($s);
                }
                $end = strpos($data, '>', $pos + 1);
                if ($end === false) {
                    throw new PsError('syntaxerror', 'unterminated hex string');
                }
                $hex = preg_replace('/[' . preg_quote(self::WHITE, '/') . ']+/', '', substr($data, $pos + 1, $end - $pos - 1)) ?? '';
                if (strspn($hex, '0123456789abcdefABCDEF') !== strlen($hex)) {
                    throw new PsError('syntaxerror', 'bad hex string');
                }
                if (strlen($hex) % 2 === 1) {
                    $hex .= '0';
                }
                $pos = $end + 1;

                return $vm->newString((string) hex2bin($hex));
            case '>':
                if (($data[$pos + 1] ?? '') === '>') {
                    $pos += 2;

                    return PsName::exe('>>');
                }
                throw new PsError('syntaxerror', 'unexpected >');
            case ')':
                throw new PsError('syntaxerror', 'unexpected )');
            case '[':
            case ']':
                $pos++;

                return PsName::exe($c);
            case '/':
                $immediate = ($data[$pos + 1] ?? '') === '/';
                $start = $pos + ($immediate ? 2 : 1);
                $n = strcspn($data, self::DELIMS, $start);
                $name = substr($data, $start, $n);
                $pos = $start + $n;
                if ($topLevel) {
                    self::skipOneWhite($data, $len, $pos);
                }
                if ($immediate) {
                    $v = $vm->lookup($name);
                    if ($v === null) {
                        throw new PsError('undefined', '//' . $name);
                    }

                    return $v;
                }

                return PsName::lit($name);
        }
        $o = ord($c);
        if ($o >= 128 && $o <= 159) {
            throw new PsError('syntaxerror', 'binary tokens are not supported');
        }
        $n = strcspn($data, self::DELIMS, $pos);
        $tok = substr($data, $pos, $n);
        $pos += $n;
        if ($topLevel) {
            self::skipOneWhite($data, $len, $pos);
        }

        return self::number($tok) ?? PsName::exe($tok);
    }

    /** A token that is a number, or null when it is a name. */
    public static function number(string $tok): int|float|null
    {
        $c = $tok[0];
        if (!($c === '+' || $c === '-' || $c === '.' || ($c >= '0' && $c <= '9'))) {
            return null;
        }
        if (preg_match('/^[+-]?\d+$/', $tok) === 1) {
            $v = (int) $tok;
            $f = (float) $tok;

            return ($f > 2147483647.0 || $f < -2147483648.0) ? $f : $v;
        }
        if (preg_match('/^[+-]?(?:\d+\.\d*|\.\d+|\d+)(?:[eE][+-]?\d+)?$/', $tok) === 1) {
            return (float) $tok;
        }
        if (preg_match('/^(\d{1,2})#([0-9A-Za-z]+)$/', $tok, $m) === 1) {
            $radix = (int) $m[1];
            if ($radix < 2 || $radix > 36) {
                return null;
            }
            $v = 0;
            foreach (str_split(strtolower($m[2])) as $d) {
                $digit = ctype_digit($d) ? ord($d) - 48 : ord($d) - 87;
                if ($digit >= $radix) {
                    return null;
                }
                $v = $v * $radix + $digit;
                if ($v > 0xFFFFFFFF) {
                    return null;
                }
            }

            return $v > 0x7FFFFFFF ? $v - 0x100000000 : $v; // radix numbers are 32-bit two's complement
        }

        return null;
    }

    private static function skipOneWhite(string $data, int $len, int &$pos): void
    {
        if ($pos < $len && strpos(self::WHITE, $data[$pos]) !== false) {
            $pos++;
            if ($data[$pos - 1] === "\r" && $pos < $len && $data[$pos] === "\n") {
                $pos++;
            }
        }
    }

    private static function literalString(string $data, int $len, int &$pos): string
    {
        $pos++;
        $depth = 1;
        $out = '';
        while ($pos < $len) {
            $n = strcspn($data, "()\\\r", $pos);
            $out .= substr($data, $pos, $n);
            $pos += $n;
            if ($pos >= $len) {
                break;
            }
            $ch = $data[$pos++];
            if ($ch === '(') {
                $depth++;
                $out .= '(';
            } elseif ($ch === ')') {
                if (--$depth === 0) {
                    return $out;
                }
                $out .= ')';
            } elseif ($ch === "\r") {
                $out .= "\n";
                if ($pos < $len && $data[$pos] === "\n") {
                    $pos++;
                }
            } else { // backslash
                if ($pos >= $len) {
                    break;
                }
                $e = $data[$pos++];
                switch ($e) {
                    case 'n': $out .= "\n"; break;
                    case 'r': $out .= "\r"; break;
                    case 't': $out .= "\t"; break;
                    case 'b': $out .= "\x08"; break;
                    case 'f': $out .= "\x0C"; break;
                    case "\r":
                        if ($pos < $len && $data[$pos] === "\n") {
                            $pos++;
                        }
                        break;
                    case "\n":
                        break;
                    default:
                        if ($e >= '0' && $e <= '7') {
                            $oct = $e;
                            while (strlen($oct) < 3 && $pos < $len && $data[$pos] >= '0' && $data[$pos] <= '7') {
                                $oct .= $data[$pos++];
                            }
                            $out .= chr(octdec($oct) & 0xFF);
                        } else {
                            $out .= $e; // \\ \( \) and unknown escapes keep the character
                        }
                }
            }
        }
        throw new PsError('syntaxerror', 'unterminated string');
    }
}
