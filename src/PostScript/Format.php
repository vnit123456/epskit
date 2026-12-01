<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * Text forms of objects: cvs / = (text), == (syntax), and short descriptions for error reports.
 */
final class Format
{
    public static function real(float $v): string
    {
        if (is_nan($v)) {
            return 'nan';
        }
        if (is_infinite($v)) {
            return $v > 0 ? 'inf' : '-inf';
        }
        $s = sprintf('%.6g', $v);
        if (str_contains($s, 'e')) {
            [$m, $e] = explode('e', $s); // C-style exponent: sign and at least two digits

            return $m . 'e' . ($e[0] === '-' ? '-' : '+') . str_pad(ltrim(substr($e, 1), '0'), 2, '0', STR_PAD_LEFT);
        }

        return str_contains($s, '.') ? $s : $s . '.0';
    }

    /** cvs: the text of simple objects, "--nostringval--" for others. */
    public static function cvs(mixed $v): string
    {
        return match (true) {
            is_int($v) => (string) $v,
            is_float($v) => self::real($v),
            is_bool($v) => $v ? 'true' : 'false',
            $v instanceof PsName => $v->name,
            $v instanceof PsString => $v->value(),
            $v instanceof PsOperator => $v->name,
            default => '--nostringval--',
        };
    }

    /** ==: a syntax-like form, depth-limited. */
    public static function syntax(mixed $v, int $depth = 0): string
    {
        if ($depth > 8) {
            return '...';
        }

        return match (true) {
            is_int($v) => (string) $v,
            is_float($v) => self::real($v),
            is_bool($v) => $v ? 'true' : 'false',
            $v instanceof PsNull => 'null',
            $v instanceof PsMark => '-mark-',
            $v instanceof PsName => ($v->exec ? '' : '/') . $v->name,
            $v instanceof PsString => self::stringSyntax($v->value()),
            $v instanceof PsOperator => '--' . $v->name . '--',
            $v instanceof PsArray => ($v->exec ? '{' : '[') . implode(' ', array_map(static fn ($x) => self::syntax($x, $depth + 1), $v->items())) . ($v->exec ? '}' : ']'),
            $v instanceof PsDict => '-dict-',
            $v instanceof PsFile => '-file-',
            $v instanceof PsSave => '-save-',
            $v instanceof PsFontId => '-fontID-',
            $v instanceof PsGState => '-gstate-',
            default => '-' . get_debug_type($v) . '-',
        };
    }

    /** A short description for error reports. */
    public static function brief(mixed $v): string
    {
        $s = self::syntax($v, 7);

        return strlen($s) > 80 ? substr($s, 0, 77) . '...' : $s;
    }

    private static function stringSyntax(string $s): string
    {
        $out = '(';
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            $o = ord($c);
            if ($c === '(' || $c === ')' || $c === '\\') {
                $out .= '\\' . $c;
            } elseif ($o < 32 || $o > 126) {
                $out .= match ($c) {
                    "\n" => '\\n', "\r" => '\\r', "\t" => '\\t', "\x08" => '\\b', "\x0C" => '\\f',
                    default => sprintf('\\%03o', $o),
                };
            } else {
                $out .= $c;
            }
        }

        return $out . ')';
    }
}
