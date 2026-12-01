<?php

declare(strict_types=1);

namespace Epskit\PostScript\Ops;

use Epskit\PostScript\Access;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\LoopFrame;
use Epskit\PostScript\PsArray;
use Epskit\PostScript\PsDict;
use Epskit\PostScript\PsError;
use Epskit\PostScript\PsName;
use Epskit\PostScript\PsString;

/**
 * Named resources (PLRM 3.9): categories hold instances; Font resources are the font directories.
 * Also provides the CIDInit procedure set used to define CMaps.
 */
final class ResourceOps
{
    private const CATEGORIES = ['Font', 'CIDFont', 'CMap', 'FontSet', 'Encoding', 'Form', 'Pattern', 'ProcSet', 'ColorSpace',
        'Halftone', 'ColorRendering', 'IdiomSet', 'InkParams', 'TrapParams', 'OutputDevice', 'ControlLanguage', 'Localization',
        'PDL', 'HWOptions', 'Filter', 'ColorSpaceFamily', 'Emulator', 'IODevice', 'ColorRenderingType', 'FMapType', 'FontType',
        'FormType', 'HalftoneType', 'ImageType', 'PatternType', 'FunctionType', 'ShadingType', 'TrappingType', 'CIDFontType',
        'Generic', 'Category'];

    /** @var array<int, list<int>> counts given to begin… CMap operators, per interpreter */
    private static array $cmapCounts = [];

    public static function install(Interpreter $vm): void
    {
        $vm->global = true;
        foreach (self::CATEGORIES as $c) {
            $vm->resources[$c] = $vm->newDict(16);
        }
        $implicit = [
            'Filter' => ['ASCIIHexDecode', 'ASCII85Decode', 'RunLengthDecode', 'LZWDecode', 'FlateDecode', 'SubFileDecode',
                'ReusableStreamDecode', 'DCTDecode', 'ASCIIHexEncode', 'ASCII85Encode', 'RunLengthEncode', 'LZWEncode',
                'FlateEncode', 'NullEncode'],
            'ColorSpaceFamily' => ['DeviceGray', 'DeviceRGB', 'DeviceCMYK', 'Indexed', 'Separation', 'DeviceN', 'Pattern',
                'CIEBasedA', 'CIEBasedABC', 'CIEBasedDEF', 'CIEBasedDEFG'],
            'FontType' => [0, 1, 2, 3, 9, 10, 11, 32, 42], 'FMapType' => [2, 3, 4, 5, 6, 7, 8, 9], 'ImageType' => [1, 3, 4],
            'PatternType' => [1, 2], 'ShadingType' => [1, 2, 3, 4, 5, 6, 7], 'FunctionType' => [0, 2, 3, 4],
            'HalftoneType' => [1, 2, 3, 4, 5, 6, 10, 16], 'FormType' => [1], 'CIDFontType' => [0, 1, 2], 'ColorRenderingType' => [1],
            'Emulator' => [], 'IODevice' => [],
        ];
        foreach ($implicit as $cat => $keys) {
            foreach ($keys as $k) {
                $vm->resources[$cat]->vals[Interpreter::key(is_int($k) ? $k : PsName::lit($k))] = is_int($k) ? $k : PsName::lit($k);
                if (is_int($k)) {
                    $vm->resources[$cat]->keyObjs[Interpreter::key($k)] = $k;
                }
            }
        }
        foreach (self::CATEGORIES as $c) {
            $d = $vm->newDict(4);
            $d->vals['Category'] = PsName::lit($c);
            $d->vals['InstanceType'] = PsName::lit('dicttype');
            $vm->resources['Category']->vals[$c] = $d;
        }
        $crd = $vm->newDict(8);
        $crd->vals = ['ColorRenderingType' => 1, 'WhitePoint' => $vm->newArray([0.9505, 1.0, 1.089])];
        $vm->resources['ColorRendering']->vals['DefaultColorRendering'] = $crd;
        $vm->resources['ProcSet']->vals['CIDInit'] = self::cidInit($vm);
        $vm->global = false;

        $vm->op('defineresource', static function () use ($vm): void {
            $category = $vm->popNameText();
            $instance = $vm->pop();
            $key = $vm->pop();
            $vm->push(self::define($vm, $key, $instance, $category));
        });
        $vm->op('undefineresource', static function () use ($vm): void {
            $category = $vm->popNameText();
            $key = $vm->pop();
            if ($category === 'Font') {
                foreach ([$vm->fontDirectory, $vm->globalFontDirectory] as $dir) {
                    unset($dir->vals[Interpreter::key($key)]);
                }

                return;
            }
            $cat = $vm->resources[$category] ?? throw new PsError('undefined', $category);
            unset($cat->vals[Interpreter::key($key)]);
        });
        $vm->op('findresource', static function () use ($vm): void {
            $category = $vm->popNameText();
            $key = $vm->pop();
            $vm->push(self::find($vm, $key, $category));
        });
        $vm->op('resourcestatus', static function () use ($vm): void {
            $category = $vm->popNameText();
            $key = $vm->pop();
            if (!isset($vm->resources[$category])) {
                throw new PsError('undefined', $category);
            }
            if (self::tryFind($vm, $key, $category, false) !== null) {
                $vm->push(1);
                $vm->push(0);
                $vm->push(true);
            } else {
                $vm->push(false);
            }
        });
        $vm->op('resourceforall', static function () use ($vm): void {
            $category = $vm->popNameText();
            $scratch = $vm->popString();
            $proc = $vm->popProc();
            $template = $vm->pop();
            $pattern = $template instanceof PsName ? $template->name : ($template instanceof PsString ? $template->value() : throw new PsError('typecheck'));
            $regex = '/^' . str_replace(['\\*', '\\?'], ['.*', '.'], preg_quote($pattern, '/')) . '$/s';
            $keys = array_keys(self::instances($vm, $category));
            $entries = [];
            foreach ($keys as $k) {
                $k = (string) $k;
                if ($k === '' || $k[0] === "\0" || preg_match($regex, $k) !== 1 || strlen($k) > $scratch->len) {
                    continue;
                }
                $s = clone $scratch;
                $entries[] = [[self::copyInto($scratch, $k)], 0];
                unset($s);
            }
            $vm->pushFrame(new LoopFrame(LoopFrame::FORALL_LIST, $proc, $entries, null));
        });
    }

    /** @return array<string, mixed> */
    private static function instances(Interpreter $vm, string $category): array
    {
        if ($category === 'Font') {
            return $vm->fontDirectory->vals + $vm->globalFontDirectory->vals;
        }
        if ($category === 'Encoding') {
            return ['StandardEncoding' => true, 'ISOLatin1Encoding' => true] + ($vm->resources['Encoding']->vals ?? []);
        }

        return ($vm->resources[$category] ?? throw new PsError('undefined', $category))->vals;
    }

    private static function copyInto(PsString $scratch, string $text): PsString
    {
        $scratch->write(0, $text);

        return $scratch->sub(0, strlen($text));
    }

    public static function define(Interpreter $vm, mixed $key, mixed $instance, string $category): mixed
    {
        if ($category === 'Font' || ($category === 'CIDFont' && $instance instanceof PsDict)) {
            if (!$instance instanceof PsDict) {
                throw new PsError('typecheck');
            }
            if ($category === 'Font') {
                return FontOps::defineFont($vm, $key, $instance);
            }
        }
        if ($category === 'Category') {
            if (!$instance instanceof PsDict) {
                throw new PsError('typecheck');
            }
            $vm->resources[Interpreter::key($key)] ??= $vm->newDict(16);
        }
        $cat = $vm->resources[$category] ?? throw new PsError('undefined', 'resource category ' . $category);
        $saved = $cat->access;
        $cat->access = Access::UNLIMITED;
        $vm->dictPut($cat, $key, $instance);
        $cat->access = $saved;

        return $instance;
    }

    /** findresource; Font falls back to a substitute font, other categories raise undefinedresource. */
    public static function find(Interpreter $vm, mixed $key, string $category): mixed
    {
        if ($category === 'Font') {
            return FontOps::findFont($vm, $key);
        }
        $r = self::tryFind($vm, $key, $category);
        if ($r === null) {
            throw new PsError('undefinedresource', $category . ' ' . Interpreter::key($key));
        }

        return $r;
    }

    public static function tryFind(Interpreter $vm, mixed $key, string $category, bool $fontFallback = false): mixed
    {
        $k = Interpreter::key($key);
        if ($category === 'Font') {
            return $vm->fontDirectory->vals[$k] ?? $vm->globalFontDirectory->vals[$k] ?? null;
        }
        if ($category === 'Encoding' && ($k === 'StandardEncoding' || $k === 'ISOLatin1Encoding')) {
            return $vm->systemdict->vals[$k];
        }
        if (!isset($vm->resources[$category])) {
            throw new PsError('undefined', 'resource category ' . $category);
        }

        return $vm->resources[$category]->vals[$k] ?? null;
    }

    /** The CIDInit procedure set: operators that build CMap dictionaries (PLRM 5.11.4). */
    private static function cidInit(Interpreter $vm): PsDict
    {
        $d = $vm->newDict(32);
        $id = spl_object_id($vm);
        self::$cmapCounts[$id] = [];
        $vm->op('begincmap', static function (): void {
        }, $d);
        $vm->op('endcmap', static function (): void {
        }, $d);
        $vm->op('usecmap', static function () use ($vm): void {
            $vm->dictPut($vm->currentDict(), PsName::lit('UseCMap'), $vm->pop());
        }, $d);
        $vm->op('usefont', static function () use ($vm): void {
            $vm->popInt();
        }, $d);
        foreach (['beginrearrangedfont' => 2, 'endrearrangedfont' => 0, 'beginusematrix' => 1, 'endusematrix' => 1] as $name => $pops) {
            $vm->op($name, static function () use ($vm, $pops): void {
                for ($i = 0; $i < $pops; $i++) {
                    $vm->pop();
                }
            }, $d);
        }
        $groups = ['codespacerange' => ['CodeSpaceRange', 2], 'cidrange' => ['CIDRange', 3], 'cidchar' => ['CIDChar', 2],
            'bfrange' => ['BFRange', 3], 'bfchar' => ['BFChar', 2], 'notdefrange' => ['NotdefRange', 3], 'notdefchar' => ['NotdefChar', 2]];
        foreach ($groups as $suffix => [$key, $width]) {
            $vm->op('begin' . $suffix, static function () use ($vm, $id): void {
                $n = $vm->popInt();
                if ($n < 0 || $n > 10000) {
                    throw new PsError('rangecheck');
                }
                self::$cmapCounts[$id][] = $n;
            }, $d);
            $vm->op('end' . $suffix, static function () use ($vm, $id, $key, $width): void {
                $n = array_pop(self::$cmapCounts[$id]) ?? throw new PsError('undefined');
                $total = $n * $width;
                if ($total > count($vm->o)) {
                    throw new PsError('stackunderflow');
                }
                $items = $total > 0 ? array_splice($vm->o, count($vm->o) - $total) : [];
                $cur = $vm->currentDict();
                $existing = $cur->vals[$key] ?? null;
                $all = $existing instanceof PsArray ? array_merge($existing->items(), $items) : $items;
                $vm->dictPut($cur, PsName::lit($key), $vm->newArray($all));
            }, $d);
        }
        $vm->op('StartData', static function () use ($vm): void {
            $count = $vm->popInt();
            $vm->popString();
            $f = $vm->currentFile();
            $data = $f?->read($count) ?? '';
            $vm->dictPut($vm->currentDict(), PsName::lit('GlyphData'), $vm->newString($data));
        }, $d);
        $d->access = Access::READ_ONLY;

        return $d;
    }
}
