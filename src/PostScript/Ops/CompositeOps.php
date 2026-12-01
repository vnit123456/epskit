<?php

declare(strict_types=1);

namespace Epskit\PostScript\Ops;

use Epskit\PostScript\Access;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\PsArray;
use Epskit\PostScript\PsDict;
use Epskit\PostScript\PsError;
use Epskit\PostScript\PsGState;
use Epskit\PostScript\PsMark;
use Epskit\PostScript\PsName;
use Epskit\PostScript\PsNull;
use Epskit\PostScript\PsString;

/** Array, packed array, string and polymorphic composite operators (PLRM 8.1). */
final class CompositeOps
{
    public static function install(Interpreter $vm): void
    {
        $vm->op('array', static function () use ($vm): void {
            $n = $vm->popInt();
            if ($n < 0 || $n > $vm->limits->arrayLength) {
                throw new PsError($n < 0 ? 'rangecheck' : 'limitcheck');
            }
            $vm->o[] = $vm->newArray(array_fill(0, $n, PsNull::get()));
        });
        $vm->op('[', static function () use ($vm): void {
            $vm->push(PsMark::get());
        });
        $vm->op(']', static function () use ($vm): void {
            $n = $vm->countToMark();
            $items = $n > 0 ? array_slice($vm->o, count($vm->o) - $n) : [];
            array_splice($vm->o, count($vm->o) - $n - 1);
            $vm->o[] = $vm->newArray($items);
        });
        $vm->op('packedarray', static function () use ($vm): void {
            $n = $vm->popInt();
            if ($n < 0 || $n > count($vm->o)) {
                throw new PsError($n < 0 ? 'rangecheck' : 'stackunderflow');
            }
            $items = $n > 0 ? array_splice($vm->o, count($vm->o) - $n) : [];
            $a = $vm->newArray($items);
            $a->packed = true;
            $a->access = Access::READ_ONLY;
            $vm->o[] = $a;
        });
        $vm->op('setpacking', static function () use ($vm): void {
            $vm->packing = $vm->popBool();
        });
        $vm->op('currentpacking', static function () use ($vm): void {
            $vm->push($vm->packing);
        });
        $vm->op('string', static function () use ($vm): void {
            $n = $vm->popInt();
            if ($n < 0) {
                throw new PsError('rangecheck');
            }
            if ($n > $vm->limits->stringLength) {
                throw new PsError('limitcheck');
            }
            $vm->o[] = $vm->newString(str_repeat("\0", $n));
        });

        $vm->op('length', static function () use ($vm): void {
            $v = $vm->pop();
            $vm->o[] = match (true) {
                $v instanceof PsArray, $v instanceof PsString => $v->len,
                $v instanceof PsDict => count($v->vals),
                $v instanceof PsName => strlen($v->name),
                default => throw new PsError('typecheck'),
            };
        });
        $vm->op('get', static function () use ($vm): void {
            $key = $vm->pop();
            $obj = $vm->pop();
            if ($obj instanceof PsDict) {
                $v = $obj->vals[Interpreter::key($key)] ?? null;
                if ($v === null) {
                    throw new PsError('undefined');
                }
                $vm->o[] = $v;

                return;
            }
            if (!is_int($key)) {
                throw new PsError('typecheck');
            }
            if ($obj instanceof PsArray) {
                if ($key < 0 || $key >= $obj->len) {
                    throw new PsError('rangecheck');
                }
                $vm->o[] = $obj->buf->items[$obj->off + $key];
            } elseif ($obj instanceof PsString) {
                if ($key < 0 || $key >= $obj->len) {
                    throw new PsError('rangecheck');
                }
                $vm->o[] = $obj->byteAt($key);
            } else {
                throw new PsError('typecheck');
            }
        });
        $vm->op('put', static function () use ($vm): void {
            $value = $vm->pop();
            $key = $vm->pop();
            $obj = $vm->pop();
            if ($obj instanceof PsDict) {
                $vm->dictPut($obj, $key, $value);
            } elseif ($obj instanceof PsArray) {
                if (!is_int($key)) {
                    throw new PsError('typecheck');
                }
                $vm->arrayPut($obj, $key, $value);
            } elseif ($obj instanceof PsString) {
                if (!is_int($key) || !is_int($value)) {
                    throw new PsError('typecheck');
                }
                if ($key < 0 || $key >= $obj->len || $value < 0 || $value > 255) {
                    throw new PsError('rangecheck');
                }
                if ($obj->access < Access::UNLIMITED) {
                    throw new PsError('invalidaccess');
                }
                $obj->setByte($key, $value);
            } else {
                throw new PsError('typecheck');
            }
        });
        $vm->op('getinterval', static function () use ($vm): void {
            $count = $vm->popInt();
            $index = $vm->popInt();
            $obj = $vm->pop();
            if (!$obj instanceof PsArray && !$obj instanceof PsString) {
                throw new PsError('typecheck');
            }
            if ($index < 0 || $count < 0 || $index + $count > $obj->len) {
                throw new PsError('rangecheck');
            }
            $vm->o[] = $obj->sub($index, $count);
        });
        $vm->op('putinterval', static function () use ($vm): void {
            $src = $vm->pop();
            $index = $vm->popInt();
            $dst = $vm->pop();
            if ($dst instanceof PsArray && $src instanceof PsArray) {
                $vm->arrayPutInterval($dst, $index, $src->items());
            } elseif ($dst instanceof PsString && $src instanceof PsString) {
                if ($index < 0 || $index + $src->len > $dst->len) {
                    throw new PsError('rangecheck');
                }
                if ($dst->access < Access::UNLIMITED) {
                    throw new PsError('invalidaccess');
                }
                $dst->write($index, $src->value());
            } else {
                throw new PsError('typecheck');
            }
        });
        $vm->op('copy', static function () use ($vm): void {
            $top = $vm->pop();
            if (is_int($top)) {
                if ($top < 0) {
                    throw new PsError('rangecheck');
                }
                if ($top > count($vm->o)) {
                    throw new PsError('stackunderflow');
                }
                if (count($vm->o) + $top > $vm->limits->operandStack) {
                    throw new PsError('stackoverflow');
                }
                if ($top > 0) {
                    array_push($vm->o, ...array_slice($vm->o, count($vm->o) - $top));
                }

                return;
            }
            $src = $vm->pop();
            if ($top instanceof PsArray && $src instanceof PsArray) {
                if ($src->len > $top->len) {
                    throw new PsError('rangecheck');
                }
                $vm->arrayPutInterval($top, 0, $src->items());
                $vm->o[] = $top->sub(0, $src->len);
            } elseif ($top instanceof PsString && $src instanceof PsString) {
                if ($src->len > $top->len) {
                    throw new PsError('rangecheck');
                }
                if ($top->access < Access::UNLIMITED) {
                    throw new PsError('invalidaccess');
                }
                $top->write(0, $src->value());
                $vm->o[] = $top->sub(0, $src->len);
            } elseif ($top instanceof PsDict && $src instanceof PsDict) {
                foreach ($src->vals as $k => $v) {
                    $vm->dictPut($top, $src->keyObjs[$k] ?? PsName::lit((string) $k), $v);
                }
                $vm->o[] = $top;
            } elseif ($top instanceof PsGState && $src instanceof PsGState) {
                $top->gs = $src->gs->copy();
                $vm->o[] = $top;
            } else {
                throw new PsError('typecheck');
            }
        });
        $vm->op('aload', static function () use ($vm): void {
            $a = $vm->popArray();
            if (count($vm->o) + $a->len >= $vm->limits->operandStack) {
                throw new PsError('stackoverflow');
            }
            foreach ($a->items() as $v) {
                $vm->o[] = $v;
            }
            $vm->o[] = $a;
        });
        $vm->op('astore', static function () use ($vm): void {
            $a = $vm->popArray();
            if ($a->len > count($vm->o)) {
                throw new PsError('stackunderflow');
            }
            $items = $a->len > 0 ? array_slice($vm->o, count($vm->o) - $a->len) : [];
            $vm->arrayPutInterval($a, 0, $items);
            if ($a->len > 0) {
                array_splice($vm->o, count($vm->o) - $a->len);
            }
            $vm->o[] = $a;
        });

        $vm->op('search', static function () use ($vm): void {
            $seek = $vm->popString();
            $s = $vm->popString();
            $pos = $seek->len === 0 ? 0 : strpos($s->value(), $seek->value());
            if ($pos === false) {
                $vm->o[] = $s;
                $vm->o[] = false;

                return;
            }
            $vm->o[] = $s->sub($pos + $seek->len, $s->len - $pos - $seek->len);
            $vm->o[] = $s->sub($pos, $seek->len);
            $vm->o[] = $s->sub(0, $pos);
            $vm->o[] = true;
        });
        $vm->op('anchorsearch', static function () use ($vm): void {
            $seek = $vm->popString();
            $s = $vm->popString();
            if (str_starts_with($s->value(), $seek->value())) {
                $vm->o[] = $s->sub($seek->len, $s->len - $seek->len);
                $vm->o[] = $s->sub(0, $seek->len);
                $vm->o[] = true;
            } else {
                $vm->o[] = $s;
                $vm->o[] = false;
            }
        });
    }
}
