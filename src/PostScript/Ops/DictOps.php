<?php

declare(strict_types=1);

namespace Epskit\PostScript\Ops;

use Epskit\PostScript\Access;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\PsDict;
use Epskit\PostScript\PsError;
use Epskit\PostScript\PsMark;
use Epskit\PostScript\PsName;

/** Dictionary operators (PLRM 8.1, "Dictionary Operators"). */
final class DictOps
{
    public static function install(Interpreter $vm): void
    {
        $vm->op('dict', static function () use ($vm): void {
            $vm->o[] = $vm->newDict($vm->popInt());
        });
        $vm->op('<<', static function () use ($vm): void {
            $vm->push(PsMark::get());
        });
        $vm->op('>>', static function () use ($vm): void {
            $n = $vm->countToMark();
            if ($n % 2 === 1) {
                throw new PsError('rangecheck');
            }
            $items = array_slice($vm->o, count($vm->o) - $n);
            $d = $vm->newDict(intdiv($n, 2));
            for ($i = 0; $i < $n; $i += 2) {
                $vm->dictPut($d, $items[$i], $items[$i + 1]);
            }
            array_splice($vm->o, count($vm->o) - $n - 1);
            $vm->o[] = $d;
        });
        $vm->op('maxlength', static function () use ($vm): void {
            $d = $vm->popDict();
            $vm->o[] = max($d->maxLength, count($d->vals));
        });
        $vm->op('begin', static function () use ($vm): void {
            $d = $vm->popDict();
            if (count($vm->d) >= $vm->limits->dictStack) {
                throw new PsError('dictstackoverflow');
            }
            $vm->d[] = $d;
        });
        $vm->op('end', static function () use ($vm): void {
            if (count($vm->d) <= 3) {
                throw new PsError('dictstackunderflow');
            }
            array_pop($vm->d);
        });
        $vm->op('def', static function () use ($vm): void {
            $value = $vm->pop();
            $key = $vm->pop();
            $vm->dictPut($vm->currentDict(), $key, $value);
        });
        $vm->op('load', static function () use ($vm): void {
            $key = $vm->pop();
            $v = $vm->lookup(Interpreter::key($key));
            if ($v === null) {
                throw new PsError('undefined');
            }
            $vm->o[] = $v;
        });
        $vm->op('store', static function () use ($vm): void {
            $value = $vm->pop();
            $key = $vm->pop();
            $d = $vm->where(Interpreter::key($key)) ?? $vm->currentDict();
            $vm->dictPut($d, $key, $value);
        });
        $vm->op('undef', static function () use ($vm): void {
            $key = $vm->pop();
            $vm->dictUndef($vm->popDict(), $key);
        });
        $vm->op('known', static function () use ($vm): void {
            $key = $vm->pop();
            $d = $vm->popDict();
            $vm->o[] = isset($d->vals[Interpreter::key($key)]);
        });
        $vm->op('where', static function () use ($vm): void {
            $d = $vm->where(Interpreter::key($vm->pop()));
            if ($d === null) {
                $vm->o[] = false;
            } else {
                $vm->o[] = $d;
                $vm->o[] = true;
            }
        });
        $vm->op('currentdict', static function () use ($vm): void {
            $vm->push($vm->currentDict());
        });
        $vm->op('countdictstack', static function () use ($vm): void {
            $vm->push(count($vm->d));
        });
        $vm->op('dictstack', static function () use ($vm): void {
            $a = $vm->popArray();
            if (count($vm->d) > $a->len) {
                throw new PsError('rangecheck');
            }
            $vm->arrayPutInterval($a, 0, $vm->d);
            $vm->o[] = $a->sub(0, count($vm->d));
        });
        $vm->op('cleardictstack', static function () use ($vm): void {
            $vm->d = array_slice($vm->d, 0, 3);
        });

        $sys = $vm->systemdict;
        $sys->vals['systemdict'] = $vm->systemdict;
        $sys->vals['globaldict'] = $vm->globaldict;
        $sys->vals['userdict'] = $vm->userdict;
        $sys->vals['errordict'] = $vm->errordict;
        $sys->vals['$error'] = $vm->dollarError;
        $sys->vals['statusdict'] = $vm->statusdict;
        $sys->vals['FontDirectory'] = $vm->fontDirectory;
        $sys->vals['GlobalFontDirectory'] = $vm->globalFontDirectory;
        $sys->vals['SharedFontDirectory'] = $vm->globalFontDirectory;
        $sys->vals['shareddict'] = $vm->globaldict;

        // Default error handlers: record the error in $error, then stop.
        $errors = ['configurationerror', 'dictfull', 'dictstackoverflow', 'dictstackunderflow', 'execstackoverflow',
            'interrupt', 'invalidaccess', 'invalidexit', 'invalidfileaccess', 'invalidfont', 'invalidrestore', 'ioerror',
            'limitcheck', 'nocurrentpoint', 'rangecheck', 'stackoverflow', 'stackunderflow', 'syntaxerror', 'timeout',
            'typecheck', 'undefined', 'undefinedfilename', 'undefinedresource', 'undefinedresult', 'unmatchedmark',
            'unregistered', 'VMerror'];
        foreach ($errors as $name) {
            $vm->op($name, static function () use ($vm, $name): void {
                $culprit = $vm->o !== [] ? array_pop($vm->o) : null;
                $vm->recordError($name, $culprit);
                $vm->doStop();
            }, $vm->errordict);
        }
        $vm->op('handleerror', static function () use ($vm): void {
            $e = $vm->dollarError->vals;
            $name = $e['errorname'] ?? null;
            $vm->output .= '%%[ Error: ' . ($name instanceof PsName ? $name->name : '?') . " ]%%\n";
            $vm->dollarError->vals['newerror'] = false;
        }, $vm->errordict);
        $vm->dollarError->vals['newerror'] = false;
        $vm->dollarError->vals['recordstacks'] = false;
        $vm->dollarError->vals['binary'] = false;
        $vm->errordict->access = Access::UNLIMITED;
    }
}
