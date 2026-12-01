<?php

declare(strict_types=1);

namespace Epskit\PostScript\Ops;

use Epskit\PostScript\Access;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\PsArray;
use Epskit\PostScript\PsDict;
use Epskit\PostScript\PsError;
use Epskit\PostScript\PsName;
use Epskit\PostScript\PsOperator;

/** bind, version information, interpreter parameters and other miscellaneous operators. */
final class MiscOps
{
    public const PRODUCT = 'epskit';
    public const VERSION = '3010';

    public static function install(Interpreter $vm): void
    {
        $vm->op('bind', static function () use ($vm): void {
            $p = $vm->peek();
            if (!$p instanceof PsArray) {
                throw new PsError('typecheck');
            }
            $seen = [];
            self::bind($vm, $p, $seen);
        });
        // Procedure sets read these with "systemdict /languagelevel get", so they are stored as values
        // (executing the name pushes the value, as the operator would).
        $saved = $vm->global;
        $vm->global = true;
        foreach (['version' => $vm->newString(self::VERSION), 'product' => $vm->newString(self::PRODUCT)] as $k => $s) {
            $s->access = Access::READ_ONLY;
            $vm->systemdict->vals[$k] = $s;
        }
        $vm->global = $saved;
        $vm->systemdict->vals['revision'] = 1;
        $vm->systemdict->vals['serialnumber'] = 0;
        $vm->systemdict->vals['languagelevel'] = 3;
        $vm->op('realtime', static function () use ($vm): void {
            $vm->push((int) (hrtime(true) / 1_000_000) & 0x7FFFFFFF);
        });
        $vm->op('usertime', static function () use ($vm): void {
            $vm->push((int) (hrtime(true) / 1_000_000) & 0x7FFFFFFF);
        });
        $vm->op('internaldict', static function () use ($vm): void {
            if ($vm->popInt() !== 1183615869) {
                throw new PsError('invalidaccess');
            }
            $vm->push($vm->internaldict);
        });
        $vm->op('executive', static function (): void {
            throw new PsError('invalidaccess');
        });
        $vm->op('prompt', static function (): void {
        });

        // Interpreter parameters (PLRM appendix C): accepted and remembered, never acted upon.
        foreach (['setuserparams' => $vm->userParams, 'setsystemparams' => $vm->systemParams] as $name => $store) {
            $vm->op($name, static function () use ($vm, $store): void {
                $d = $vm->popDict();
                foreach ($d->vals as $k => $v) {
                    $store->vals[$k] = $v;
                }
            });
        }
        foreach (['currentuserparams' => $vm->userParams, 'currentsystemparams' => $vm->systemParams] as $name => $store) {
            $vm->op($name, static function () use ($vm, $store): void {
                $d = $vm->newDict(count($store->vals));
                $d->vals = $store->vals;
                $vm->push($d);
            });
        }
        $vm->op('setdevparams', static function () use ($vm): void {
            $vm->popDict();
            $vm->popString();
        });
        $vm->op('currentdevparams', static function () use ($vm): void {
            $vm->popString();
            $vm->push($vm->newDict());
        });
        $vm->op('cachestatus', static function () use ($vm): void {
            foreach ([0, 4_000_000, 0, 1000, 0, 2000, 1000] as $v) {
                $vm->push($v);
            }
        });
        $vm->op('setcachelimit', static function () use ($vm): void {
            $vm->popInt();
        });
        $vm->op('setcacheparams', static function () use ($vm): void {
            $vm->popInt();
            $vm->popInt();
            $vm->clearToMark();
        });
        $vm->op('currentcacheparams', static function () use ($vm): void {
            $vm->push(\Epskit\PostScript\PsMark::get());
            $vm->push(4_000_000);
            $vm->push(2000);
        });
        $vm->op('ucachestatus', static function () use ($vm): void {
            $vm->push(\Epskit\PostScript\PsMark::get());
            foreach ([0, 0, 0, 0, 0] as $v) {
                $vm->push($v);
            }
        });
        $vm->op('setucacheparams', static function () use ($vm): void {
            $vm->clearToMark();
        });

        $p = $vm->userParams;
        foreach (['MaxDictStack' => $vm->limits->dictStack, 'MaxExecStack' => $vm->limits->execStack,
            'MaxOpStack' => $vm->limits->operandStack, 'MaxLocalVM' => 100_000_000, 'VMReclaim' => 0,
            'VMThreshold' => -1, 'MaxFontItem' => 12000, 'MinFontCompress' => 100, 'MaxUPathItem' => 0,
            'MaxFormItem' => 100_000, 'MaxPatternItem' => 100_000, 'MaxScreenItem' => 100_000, 'AccurateScreens' => false,
            'HalftoneMode' => 0, 'IdiomRecognition' => false, 'MaxSuperScreen' => 1016] as $k => $v) {
            $p->vals[$k] = $v;
        }
        $vm->userParams->vals['JobName'] = $vm->newString('epskit');
        // System parameters (PLRM appendix C.3): plausible values for a large-memory device.
        $sys = ['MaxFontCache' => 4_000_000, 'CurFontCache' => 0, 'MaxOutlineCache' => 4_000_000, 'CurOutlineCache' => 0,
            'MaxUPathCache' => 1_000_000, 'CurUPathCache' => 0, 'MaxFormCache' => 4_000_000, 'CurFormCache' => 0,
            'MaxPatternCache' => 4_000_000, 'CurPatternCache' => 0, 'MaxScreenStorage' => 4_000_000, 'CurScreenStorage' => 0,
            'MaxDisplayList' => 64_000_000, 'CurDisplayList' => 0, 'MaxSourceList' => 64_000_000, 'CurSourceList' => 0,
            'MaxStoredScreenCache' => 4_000_000, 'CurStoredScreenCache' => 0, 'MaxGlobalVM' => 100_000_000, 'CurGlobalVM' => 0,
            'MaxImageBuffer' => 4_000_000, 'MaxDisplayAndSourceList' => 128_000_000, 'BuildTime' => 1, 'ByteOrder' => false,
            'RealFormat' => $vm->newString('IEEE'), 'MaxHWRenderingBuffer' => 0, 'CurInputDevice' => $vm->newString('%stdin'),
            'CurOutputDevice' => $vm->newString('%stdout'), 'FactoryDefaults' => false, 'LicenseID' => $vm->newString(''),
            'PageCount' => 0, 'Revision' => 1, 'StartJobPassword' => $vm->newString('')];
        foreach ($sys as $k => $v) {
            $vm->systemParams->vals[$k] = $v;
        }
        $sd = $vm->statusdict;
        $sd->vals['product'] = $vm->newString(self::PRODUCT);
        $sd->vals['processcolors'] = new PsOperator('processcolors', static function () use ($vm): void {
            $vm->push(4);
        });
        foreach (['setjobtimeout' => 1, 'setwaittimeout' => 1, 'setdefaulttimeouts' => 3, 'setpapertray' => 1] as $name => $pops) {
            $sd->vals[$name] = new PsOperator($name, static function () use ($vm, $pops): void {
                for ($i = 0; $i < $pops; $i++) {
                    $vm->pop();
                }
            });
        }
        $sd->vals['jobtimeout'] = new PsOperator('jobtimeout', static function () use ($vm): void {
            $vm->push(0);
        });
        $sd->vals['waittimeout'] = new PsOperator('waittimeout', static function () use ($vm): void {
            $vm->push(0);
        });
        $sd->vals['jobname'] = $vm->newString('epskit');
        $sd->vals['ignore'] = false;
    }

    /**
     * Replaces executable names whose current value is an operator by that operator, recursively in
     * nested procedures (PLRM: bind). Read-only arrays are left unchanged.
     *
     * @param array<int, true> $seen
     */
    public static function bind(Interpreter $vm, PsArray $a, array &$seen, int $depth = 0): void
    {
        $id = spl_object_id($a->buf);
        if (isset($seen[$id]) || $depth > 200) { // deeper nesting is left unbound (no unbounded PHP recursion)
            return;
        }
        $seen[$id] = true;
        $writable = $a->access === Access::UNLIMITED;
        for ($i = 0; $i < $a->len; $i++) {
            $v = $a->buf->items[$a->off + $i];
            if ($v instanceof PsName && $v->exec) {
                $val = $vm->lookup($v->name);
                if ($val instanceof PsOperator && $val->exec && $writable) {
                    $vm->arrayPut($a, $i, $val);
                }
            } elseif ($v instanceof PsArray && $v->exec) {
                self::bind($vm, $v, $seen, $depth + 1);
            }
        }
    }
}
