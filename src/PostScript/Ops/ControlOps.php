<?php

declare(strict_types=1);

namespace Epskit\PostScript\Ops;

use Epskit\PostScript\Interpreter;
use Epskit\PostScript\LoopFrame;
use Epskit\PostScript\ProcFrame;
use Epskit\PostScript\PsArray;
use Epskit\PostScript\PsDict;
use Epskit\PostScript\PsError;
use Epskit\PostScript\PsString;
use Epskit\PostScript\Signal;
use Epskit\PostScript\StoppedFrame;

/** Control operators (PLRM 8.1, "Control Operators"). */
final class ControlOps
{
    public static function install(Interpreter $vm): void
    {
        $vm->op('exec', static function () use ($vm): void {
            $vm->execValue($vm->pop());
        });
        $vm->op('if', static function () use ($vm): void {
            $proc = $vm->popProc();
            if ($vm->popBool()) {
                $vm->execValue($proc);
            }
        });
        $vm->op('ifelse', static function () use ($vm): void {
            $else = $vm->popProc();
            $then = $vm->popProc();
            $vm->execValue($vm->popBool() ? $then : $else);
        });
        $vm->op('for', static function () use ($vm): void {
            $proc = $vm->popProc();
            $limit = $vm->popNum();
            $inc = $vm->popNum();
            $init = $vm->popNum();
            if (is_int($init) && is_int($inc)) {
                $vm->pushFrame(new LoopFrame(LoopFrame::FOR, $proc, $init, $inc, $limit));
            } else {
                $vm->pushFrame(new LoopFrame(LoopFrame::FOR, $proc, (float) $init, (float) $inc, (float) $limit));
            }
        });
        $vm->op('repeat', static function () use ($vm): void {
            $proc = $vm->popProc();
            $n = $vm->popInt();
            if ($n < 0) {
                throw new PsError('rangecheck');
            }
            $vm->pushFrame(new LoopFrame(LoopFrame::REPEAT, $proc, null, null, null, $n));
        });
        $vm->op('loop', static function () use ($vm): void {
            $vm->pushFrame(new LoopFrame(LoopFrame::LOOP, $vm->popProc()));
        });
        $vm->op('forall', static function () use ($vm): void {
            $proc = $vm->popProc();
            $obj = $vm->pop();
            if ($obj instanceof PsArray) {
                $vm->pushFrame(new LoopFrame(LoopFrame::FORALL_ARRAY, $proc, $obj));
            } elseif ($obj instanceof PsString) {
                $vm->pushFrame(new LoopFrame(LoopFrame::FORALL_STRING, $proc, $obj));
            } elseif ($obj instanceof PsDict) {
                $vm->pushFrame(new LoopFrame(LoopFrame::FORALL_DICT, $proc, $obj, array_map('strval', array_keys($obj->vals))));
            } else {
                throw new PsError('typecheck');
            }
        });
        $vm->op('exit', static function () use ($vm): void {
            $vm->doExit();
        });
        $vm->op('stop', static function () use ($vm): void {
            $vm->doStop();
        });
        $vm->op('stopped', static function () use ($vm): void {
            $obj = $vm->pop();
            $vm->pushFrame(new StoppedFrame());
            $vm->execValue($obj);
        });
        $vm->op('countexecstack', static function () use ($vm): void {
            $vm->push(count($vm->e));
        });
        $vm->op('execstack', static function () use ($vm): void {
            $a = $vm->popArray();
            $procs = [];
            foreach ($vm->e as $f) {
                if ($f instanceof ProcFrame) {
                    $procs[] = new PsArray($f->buf, $f->off, $f->len, true);
                }
            }
            if (count($procs) > $a->len) {
                throw new PsError('rangecheck');
            }
            $vm->arrayPutInterval($a, 0, $procs);
            $vm->push($a->sub(0, count($procs)));
        });
        $vm->op('quit', static function (): void {
            throw new Signal(Signal::QUIT);
        });
        $vm->op('start', static function (): void {
        });
    }
}
