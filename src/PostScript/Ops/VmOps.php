<?php

declare(strict_types=1);

namespace Epskit\PostScript\Ops;

use Epskit\PostScript\Interpreter;
use Epskit\PostScript\PsArray;
use Epskit\PostScript\PsDict;
use Epskit\PostScript\PsError;
use Epskit\PostScript\PsSave;
use Epskit\PostScript\PsString;

/** Virtual memory operators (PLRM 8.1): save/restore, global/local allocation, user objects. */
final class VmOps
{
    public static function install(Interpreter $vm): void
    {
        $vm->op('save', static function () use ($vm): void {
            $vm->push($vm->save());
        });
        $vm->op('restore', static function () use ($vm): void {
            $s = $vm->pop();
            if (!$s instanceof PsSave) {
                throw new PsError('typecheck');
            }
            $vm->restore($s);
        });
        $vm->op('setglobal', static function () use ($vm): void {
            $vm->global = $vm->popBool();
        });
        $vm->op('currentglobal', static function () use ($vm): void {
            $vm->push($vm->global);
        });
        $vm->op('setshared', static function () use ($vm): void {
            $vm->global = $vm->popBool();
        });
        $vm->op('currentshared', static function () use ($vm): void {
            $vm->push($vm->global);
        });
        $vm->op('gcheck', static function () use ($vm): void {
            $v = $vm->pop();
            $vm->o[] = match (true) {
                $v instanceof PsDict => $v->global,
                $v instanceof PsArray => $v->buf->global,
                $v instanceof PsString => $v->global,
                default => true,
            };
        });
        $vm->op('vmstatus', static function () use ($vm): void {
            $vm->push($vm->saveLevel);
            $vm->push(min(2147483647, memory_get_usage()));
            $vm->push(min(2147483647, $vm->limits->memoryBytes));
        });
        $vm->op('vmreclaim', static function () use ($vm): void {
            $vm->popInt();
        });
        $vm->op('setvmthreshold', static function () use ($vm): void {
            $vm->popInt();
        });
        $vm->op('startjob', static function () use ($vm): void {
            $vm->pop();
            $vm->popBool();
            $vm->push(false); // never allowed to leave the job's save level
        });

        // User objects (PLRM 3.7.9) live in userdict /UserObjects.
        $vm->op('defineuserobject', static function () use ($vm): void {
            $value = $vm->pop();
            $index = $vm->popInt();
            if ($index < 0 || $index > 65535) {
                throw new PsError('rangecheck');
            }
            $arr = $vm->userdict->vals['UserObjects'] ?? null;
            if (!$arr instanceof PsArray || $arr->len <= $index) {
                $items = $arr instanceof PsArray ? $arr->items() : [];
                $items = array_pad($items, $index + 1, \Epskit\PostScript\PsNull::get());
                $arr = $vm->newArray($items);
                $vm->dictPut($vm->userdict, \Epskit\PostScript\PsName::lit('UserObjects'), $arr);
            }
            $vm->arrayPut($arr, $index, $value);
        });
        $vm->op('execuserobject', static function () use ($vm): void {
            $index = $vm->popInt();
            $arr = $vm->userdict->vals['UserObjects'] ?? null;
            if (!$arr instanceof PsArray || $index < 0 || $index >= $arr->len) {
                throw new PsError('undefined');
            }
            $vm->execValue($arr->get($index));
        });
        $vm->op('undefineuserobject', static function () use ($vm): void {
            $index = $vm->popInt();
            $arr = $vm->userdict->vals['UserObjects'] ?? null;
            if ($arr instanceof PsArray && $index >= 0 && $index < $arr->len) {
                $vm->arrayPut($arr, $index, \Epskit\PostScript\PsNull::get());
            }
        });
    }
}
