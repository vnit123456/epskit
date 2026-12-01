<?php

declare(strict_types=1);

namespace Epskit\PostScript\Ops;

use Epskit\PostScript\Access;
use Epskit\PostScript\Format;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\PsArray;
use Epskit\PostScript\PsDict;
use Epskit\PostScript\PsError;
use Epskit\PostScript\PsFile;
use Epskit\PostScript\PsFontId;
use Epskit\PostScript\PsGState;
use Epskit\PostScript\PsMark;
use Epskit\PostScript\PsName;
use Epskit\PostScript\PsNull;
use Epskit\PostScript\PsOperator;
use Epskit\PostScript\PsSave;
use Epskit\PostScript\PsString;
use Epskit\PostScript\Scanner;

/** Type, attribute and conversion operators (PLRM 8.1). */
final class TypeOps
{
    public static function typeName(mixed $v): string
    {
        return match (true) {
            is_int($v) => 'integertype',
            is_float($v) => 'realtype',
            is_bool($v) => 'booleantype',
            $v instanceof PsName => 'nametype',
            $v instanceof PsString => 'stringtype',
            $v instanceof PsArray => $v->packed ? 'packedarraytype' : 'arraytype',
            $v instanceof PsDict => 'dicttype',
            $v instanceof PsOperator => 'operatortype',
            $v instanceof PsMark => 'marktype',
            $v instanceof PsNull => 'nulltype',
            $v instanceof PsFile => 'filetype',
            $v instanceof PsSave => 'savetype',
            $v instanceof PsFontId => 'fonttype',
            $v instanceof PsGState => 'gstatetype',
            default => 'nulltype',
        };
    }

    public static function withExec(mixed $v, bool $exec): mixed
    {
        return match (true) {
            $v instanceof PsName => $v->withExec($exec),
            $v instanceof PsArray, $v instanceof PsString, $v instanceof PsOperator => $v->with($exec),
            $v instanceof PsFile => (static function (PsFile $f) use ($exec): PsFile {
                $f->exec = $exec;

                return $f;
            })($v),
            default => $v,
        };
    }

    public static function isExec(mixed $v): bool
    {
        return ($v instanceof PsName || $v instanceof PsArray || $v instanceof PsString || $v instanceof PsOperator || $v instanceof PsFile) && $v->exec;
    }

    public static function install(Interpreter $vm): void
    {
        $vm->op('type', static function () use ($vm): void {
            $vm->o[] = PsName::exe(self::typeName($vm->pop()));
        });
        $vm->op('cvlit', static function () use ($vm): void {
            $vm->o[] = self::withExec($vm->pop(), false);
        });
        $vm->op('cvx', static function () use ($vm): void {
            $vm->o[] = self::withExec($vm->pop(), true);
        });
        $vm->op('xcheck', static function () use ($vm): void {
            $vm->o[] = self::isExec($vm->pop());
        });
        foreach (['executeonly' => Access::EXECUTE_ONLY, 'noaccess' => Access::NONE, 'readonly' => Access::READ_ONLY] as $name => $level) {
            $vm->op($name, static function () use ($vm, $level): void {
                $v = $vm->pop();
                if ($v instanceof PsDict) {
                    if ($level === Access::EXECUTE_ONLY) {
                        throw new PsError('typecheck');
                    }
                    $v->access = min($v->access, $level);
                    $vm->o[] = $v;
                } elseif ($v instanceof PsArray || $v instanceof PsString) {
                    $c = clone $v;
                    $c->access = min($v->access, $level);
                    $vm->o[] = $c;
                } elseif ($v instanceof PsFile) {
                    $vm->o[] = $v;
                } else {
                    throw new PsError('typecheck');
                }
            });
        }
        $vm->op('rcheck', static function () use ($vm): void {
            $vm->o[] = self::access($vm->pop()) >= Access::READ_ONLY;
        });
        $vm->op('wcheck', static function () use ($vm): void {
            $vm->o[] = self::access($vm->pop()) === Access::UNLIMITED;
        });
        $vm->op('cvi', static function () use ($vm): void {
            $v = $vm->pop();
            if ($v instanceof PsString) {
                $v = self::parseNumber($vm, $v->value());
            }
            if (is_int($v)) {
                $vm->o[] = $v;
            } elseif (is_float($v)) {
                $t = $v < 0 ? ceil($v) : floor($v);
                if ($t > 2147483647 || $t < -2147483648 || is_nan($t)) {
                    throw new PsError('rangecheck');
                }
                $vm->o[] = (int) $t;
            } else {
                throw new PsError('typecheck');
            }
        });
        $vm->op('cvr', static function () use ($vm): void {
            $v = $vm->pop();
            if ($v instanceof PsString) {
                $v = self::parseNumber($vm, $v->value());
            }
            if (!is_int($v) && !is_float($v)) {
                throw new PsError('typecheck');
            }
            $vm->o[] = (float) $v;
        });
        $vm->op('cvn', static function () use ($vm): void {
            $v = $vm->pop();
            if ($v instanceof PsName) {
                $vm->o[] = $v;

                return;
            }
            if (!$v instanceof PsString) {
                throw new PsError('typecheck');
            }
            $vm->o[] = $v->exec ? PsName::exe($v->value()) : PsName::lit($v->value());
        });
        $vm->op('cvs', static function () use ($vm): void {
            $s = $vm->popString();
            $v = $vm->pop();
            $vm->o[] = self::writeInto($s, Format::cvs($v));
        });
        $vm->op('cvrs', static function () use ($vm): void {
            $s = $vm->popString();
            $radix = $vm->popInt();
            $num = $vm->popNum();
            if ($radix < 2 || $radix > 36) {
                throw new PsError('rangecheck');
            }
            if ($radix === 10) {
                $text = is_int($num) ? (string) $num : Format::real($num);
            } else {
                $n = is_int($num) ? $num : (int) ($num < 0 ? ceil($num) : floor($num));
                $text = strtoupper(base_convert((string) ($n & 0xFFFFFFFF), 10, $radix));
            }
            $vm->o[] = self::writeInto($s, $text);
        });
    }

    public static function access(mixed $v): int
    {
        if ($v instanceof PsDict || $v instanceof PsArray || $v instanceof PsString) {
            return $v->access;
        }
        if ($v instanceof PsFile) {
            return Access::UNLIMITED;
        }
        throw new PsError('typecheck');
    }

    /** Writes text at the start of a string and returns the substring written (rangecheck if too small). */
    public static function writeInto(PsString $s, string $text): PsString
    {
        if (strlen($text) > $s->len) {
            throw new PsError('rangecheck');
        }
        if ($s->access < Access::UNLIMITED) {
            throw new PsError('invalidaccess');
        }
        $s->write(0, $text);

        return $s->sub(0, strlen($text));
    }

    private static function parseNumber(Interpreter $vm, string $text): int|float
    {
        $tok = Scanner::fromString($vm, $text);
        if ($tok === null || (!is_int($tok[0]) && !is_float($tok[0]))) {
            throw new PsError('syntaxerror');
        }

        return $tok[0];
    }
}
