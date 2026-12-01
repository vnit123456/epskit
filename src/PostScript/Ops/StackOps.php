<?php

declare(strict_types=1);

namespace Epskit\PostScript\Ops;

use Epskit\PostScript\Interpreter;
use Epskit\PostScript\PsError;
use Epskit\PostScript\PsMark;

/** Operand stack operators (PLRM 8.1, "Operand Stack Manipulation"). */
final class StackOps
{
    public static function install(Interpreter $vm): void
    {
        $vm->op('pop', static function () use ($vm): void {
            $vm->pop();
        });
        $vm->op('exch', static function () use ($vm): void {
            $b = $vm->pop();
            $a = $vm->pop();
            $vm->o[] = $b;
            $vm->o[] = $a;
        });
        $vm->op('dup', static function () use ($vm): void {
            $vm->push($vm->peek());
        });
        $vm->op('index', static function () use ($vm): void {
            $n = $vm->popInt();
            if ($n < 0) {
                throw new PsError('rangecheck');
            }
            $vm->push($vm->peek($n));
        });
        $vm->op('roll', static function () use ($vm): void {
            $j = $vm->popInt();
            $n = $vm->popInt();
            $count = count($vm->o);
            if ($n < 0) {
                throw new PsError('rangecheck');
            }
            if ($n > $count) {
                throw new PsError('stackunderflow');
            }
            if ($n === 0) {
                return;
            }
            $j %= $n;
            if ($j < 0) {
                $j += $n;
            }
            if ($j === 0) {
                return;
            }
            $top = array_splice($vm->o, $count - $n);
            // roll by j: the top j elements move to the bottom of the group
            $vm->o = array_merge($vm->o, array_slice($top, $n - $j), array_slice($top, 0, $n - $j));
        });
        $vm->op('clear', static function () use ($vm): void {
            $vm->o = [];
        });
        $vm->op('count', static function () use ($vm): void {
            $vm->push(count($vm->o));
        });
        $vm->op('mark', static function () use ($vm): void {
            $vm->push(PsMark::get());
        });
        $vm->op('cleartomark', static function () use ($vm): void {
            $n = $vm->countToMark();
            array_splice($vm->o, count($vm->o) - $n - 1);
        });
        $vm->op('counttomark', static function () use ($vm): void {
            $vm->push($vm->countToMark());
        });
    }
}
