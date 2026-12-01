<?php

declare(strict_types=1);

namespace Epskit\PostScript\Ops;

use Epskit\PostScript\Interpreter;
use Epskit\PostScript\PsArray;
use Epskit\PostScript\PsError;
use Epskit\PostScript\PsName;
use Epskit\PostScript\PsNull;
use Epskit\PostScript\PsString;

/** Arithmetic, relational, boolean and bitwise operators (PLRM 8.1). */
final class MathOps
{
    private static int $seed = 1;

    /** PostScript integers are 32-bit: results outside that range become reals. */
    public static function fit(int|float $v): int|float
    {
        return is_int($v) && ($v > 2147483647 || $v < -2147483648) ? (float) $v : $v;
    }

    public static function install(Interpreter $vm): void
    {
        $vm->op('add', static function () use ($vm): void {
            $b = $vm->popNum();
            $a = $vm->popNum();
            $vm->o[] = self::fit($a + $b);
        });
        $vm->op('sub', static function () use ($vm): void {
            $b = $vm->popNum();
            $a = $vm->popNum();
            $vm->o[] = self::fit($a - $b);
        });
        $vm->op('mul', static function () use ($vm): void {
            $b = $vm->popNum();
            $a = $vm->popNum();
            $vm->o[] = self::fit($a * $b);
        });
        $vm->op('div', static function () use ($vm): void {
            $b = $vm->popNum();
            $a = $vm->popNum();
            if ($b == 0) {
                throw new PsError('undefinedresult');
            }
            $vm->o[] = (float) $a / $b;
        });
        $vm->op('idiv', static function () use ($vm): void {
            $b = $vm->popInt();
            $a = $vm->popInt();
            if ($b === 0) {
                throw new PsError('undefinedresult');
            }
            $vm->o[] = self::fit(intdiv($a, $b));
        });
        $vm->op('mod', static function () use ($vm): void {
            $b = $vm->popInt();
            $a = $vm->popInt();
            if ($b === 0) {
                throw new PsError('undefinedresult');
            }
            $vm->o[] = $a % $b;
        });
        $vm->op('abs', static function () use ($vm): void {
            $vm->o[] = self::fit(abs($vm->popNum()));
        });
        $vm->op('neg', static function () use ($vm): void {
            $vm->o[] = self::fit(-$vm->popNum());
        });
        $vm->op('ceiling', static function () use ($vm): void {
            $a = $vm->popNum();
            $vm->o[] = is_int($a) ? $a : ceil($a);
        });
        $vm->op('floor', static function () use ($vm): void {
            $a = $vm->popNum();
            $vm->o[] = is_int($a) ? $a : floor($a);
        });
        $vm->op('round', static function () use ($vm): void {
            $a = $vm->popNum();
            $vm->o[] = is_int($a) ? $a : floor($a + 0.5);
        });
        $vm->op('truncate', static function () use ($vm): void {
            $a = $vm->popNum();
            $vm->o[] = is_int($a) ? $a : ($a < 0 ? ceil($a) : floor($a));
        });
        $vm->op('sqrt', static function () use ($vm): void {
            $a = $vm->popNum();
            if ($a < 0) {
                throw new PsError('rangecheck');
            }
            $vm->o[] = sqrt($a);
        });
        $vm->op('atan', static function () use ($vm): void {
            $den = $vm->popFloat();
            $num = $vm->popFloat();
            if ($num == 0 && $den == 0) {
                throw new PsError('undefinedresult');
            }
            $deg = rad2deg(atan2($num, $den));
            $vm->o[] = $deg < 0 ? $deg + 360.0 : $deg;
        });
        $vm->op('cos', static function () use ($vm): void {
            $vm->o[] = self::trig(cos(deg2rad($vm->popFloat())));
        });
        $vm->op('sin', static function () use ($vm): void {
            $vm->o[] = self::trig(sin(deg2rad($vm->popFloat())));
        });
        $vm->op('exp', static function () use ($vm): void {
            $e = $vm->popFloat();
            $b = $vm->popFloat();
            if ($b < 0 && floor($e) != $e) {
                throw new PsError('undefinedresult');
            }
            $r = $b ** $e;
            if (is_nan($r) || is_infinite($r)) {
                throw new PsError('undefinedresult');
            }
            $vm->o[] = (float) $r;
        });
        $vm->op('ln', static function () use ($vm): void {
            $a = $vm->popFloat();
            if ($a <= 0) {
                throw new PsError('rangecheck');
            }
            $vm->o[] = log($a);
        });
        $vm->op('log', static function () use ($vm): void {
            $a = $vm->popFloat();
            if ($a <= 0) {
                throw new PsError('rangecheck');
            }
            $vm->o[] = log10($a);
        });
        $vm->op('rand', static function () use ($vm): void {
            self::$seed = (int) ((self::$seed * 1103515245 + 12345) & 0x7FFFFFFF);
            $vm->push(self::$seed);
        });
        $vm->op('srand', static function () use ($vm): void {
            self::$seed = $vm->popInt() & 0x7FFFFFFF;
        });
        $vm->op('rrand', static function () use ($vm): void {
            $vm->push(self::$seed);
        });

        // relational
        $vm->op('eq', static function () use ($vm): void {
            $b = $vm->pop();
            $a = $vm->pop();
            $vm->o[] = self::equal($a, $b);
        });
        $vm->op('ne', static function () use ($vm): void {
            $b = $vm->pop();
            $a = $vm->pop();
            $vm->o[] = !self::equal($a, $b);
        });
        foreach (['gt' => 1, 'ge' => 2, 'lt' => 3, 'le' => 4] as $name => $kind) {
            $vm->op($name, static function () use ($vm, $kind): void {
                $b = $vm->pop();
                $a = $vm->pop();
                $c = self::compare($a, $b);
                $vm->o[] = match ($kind) {
                    1 => $c > 0,
                    2 => $c >= 0,
                    3 => $c < 0,
                    4 => $c <= 0,
                };
            });
        }

        // boolean and bitwise
        $vm->op('and', static function () use ($vm): void {
            [$a, $b] = self::logicalPair($vm);
            $vm->o[] = is_bool($a) ? ($a && $b) : ($a & $b);
        });
        $vm->op('or', static function () use ($vm): void {
            [$a, $b] = self::logicalPair($vm);
            $vm->o[] = is_bool($a) ? ($a || $b) : ($a | $b);
        });
        $vm->op('xor', static function () use ($vm): void {
            [$a, $b] = self::logicalPair($vm);
            $vm->o[] = is_bool($a) ? ($a xor $b) : ($a ^ $b);
        });
        $vm->op('not', static function () use ($vm): void {
            $a = $vm->pop();
            if (is_bool($a)) {
                $vm->o[] = !$a;
            } elseif (is_int($a)) {
                $vm->o[] = ~$a;
            } else {
                throw new \Epskit\PostScript\PsError('typecheck');
            }
        });
        $vm->op('bitshift', static function () use ($vm): void {
            $shift = $vm->popInt();
            $a = $vm->popInt() & 0xFFFFFFFF;
            $r = $shift >= 0 ? ($shift >= 32 ? 0 : ($a << $shift) & 0xFFFFFFFF) : ($shift <= -32 ? 0 : $a >> -$shift);
            $vm->o[] = $r > 0x7FFFFFFF ? $r - 0x100000000 : $r;
        });

        $vm->systemdict->vals['true'] = true;
        $vm->systemdict->vals['false'] = false;
        $vm->systemdict->vals['null'] = PsNull::get();
    }

    private static function trig(float $v): float
    {
        return abs($v) < 1e-12 ? 0.0 : $v;
    }

    /** @return array{bool|int, bool|int} */
    private static function logicalPair(Interpreter $vm): array
    {
        $b = $vm->pop();
        $a = $vm->pop();
        if ((is_bool($a) && is_bool($b)) || (is_int($a) && is_int($b))) {
            return [$a, $b];
        }
        throw new PsError('typecheck');
    }

    /** eq semantics (PLRM): numbers by value, strings and names by text, composites by identity. */
    public static function equal(mixed $a, mixed $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a == $b;
        }
        $ta = $a instanceof PsName ? $a->name : ($a instanceof PsString ? $a->value() : null);
        $tb = $b instanceof PsName ? $b->name : ($b instanceof PsString ? $b->value() : null);
        if ($ta !== null || $tb !== null) {
            return $ta !== null && $tb !== null && $ta === $tb;
        }
        if ($a instanceof PsArray && $b instanceof PsArray) {
            return $a->buf === $b->buf && $a->off === $b->off && $a->len === $b->len;
        }
        if ($a instanceof \Epskit\PostScript\PsOperator && $b instanceof \Epskit\PostScript\PsOperator) {
            return $a->fn === $b->fn;
        }

        return $a === $b;
    }

    private static function compare(mixed $a, mixed $b): int
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a <=> $b;
        }
        if ($a instanceof PsString && $b instanceof PsString) {
            return strcmp($a->value(), $b->value()) <=> 0;
        }
        throw new PsError('typecheck');
    }
}
