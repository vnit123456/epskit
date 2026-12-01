<?php

declare(strict_types=1);

namespace Epskit\PostScript\Ops;

use Epskit\PostScript\Access;
use Epskit\PostScript\Fonts\CidFonts;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\LoopFrame;
use Epskit\PostScript\PsArray;
use Epskit\PostScript\PsDict;
use Epskit\PostScript\PsError;
use Epskit\PostScript\PsFile;
use Epskit\PostScript\PsName;
use Epskit\PostScript\PsString;
use Epskit\PostScript\Signal;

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
    /** @var array<string, true> CMap files being loaded (a file that uses itself is not loaded again) */
    private static array $loading = [];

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
            if ($category === 'Font' || $category === 'CIDFont') {
                FontOps::definedByProgram($vm, $key);
            }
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

    /**
     * findresource; Font falls back to a substitute font, CIDFont to the configured substitute CIDFont,
     * other categories raise undefinedresource.
     */
    public static function find(Interpreter $vm, mixed $key, string $category): mixed
    {
        if ($category === 'Font') {
            return FontOps::findFont($vm, $key);
        }
        $r = self::tryFind($vm, $key, $category);
        if ($r === null && $category === 'CIDFont') {
            $r = self::substituteCidFont($vm, Interpreter::key($key), null);
        }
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

        $r = $vm->resources[$category]->vals[$k] ?? null;
        if ($r === null && $category === 'CMap' && ($key instanceof PsName || $key instanceof PsString)) {
            $r = self::loadCMap($vm, $k);
        }

        return $r;
    }

    /**
     * A CIDFont standing in for one that is not available, drawn with the substitute font configured for
     * its character collection ("Adobe-Japan1"; null: the first one configured); null when there is none.
     */
    public static function substituteCidFont(Interpreter $vm, string $name, ?string $collection): ?PsDict
    {
        $sub = $vm->fontResources->cidSubstitute($collection, $name);
        if ($sub === null) {
            return null;
        }
        $vm->warnings['font:' . $name] = 'font substituted: ' . $name . ' (drawn with ' . basename($sub->fontFile) . ')';
        [$registry, $ordering] = $collection !== null && str_contains($collection, '-') ? explode('-', $collection, 2) : ['Adobe', 'Japan1'];
        $font = CidFonts::substitute($vm, $name, $sub, $registry, $ordering);
        self::define($vm, PsName::lit($name), $font, 'CIDFont');

        return $font;
    }

    /** Runs a predefined CMap file from the configured folders; it defines the CMap resource. */
    private static function loadCMap(Interpreter $vm, string $name): mixed
    {
        if (isset(self::$loading[$name])) {
            return null;
        }
        $source = $vm->fontResources->cmapSource($name);
        if ($source === null) {
            return null;
        }
        $file = PsFile::fromString($source, $name);
        $file->exec = true;
        $savedGlobal = $vm->global;
        $savedO = $vm->o;
        $depth = count($vm->d);
        self::$loading[$name] = true;
        $vm->global = true; // like a resource from disk: not undone by restore
        try {
            $vm->callProc($file);
        } catch (Signal $s) {
            if ($s->kind !== Signal::STOP) {
                throw $s;
            }
            $vm->warnings['cmap:' . $name] = 'CMap file could not be loaded: ' . $name;
        } finally {
            unset(self::$loading[$name]);
            $vm->global = $savedGlobal;
            $vm->o = $savedO;
            if (count($vm->d) > $depth) {
                array_splice($vm->d, $depth);
            }
        }

        return $vm->resources['CMap']->vals[$name] ?? null;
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
        // (Binary|Hex) count StartData: reads the CIDFont's binary data (subroutines, CIDMap, charstrings)
        // that follows in the current file, stores it as GlyphData, defines the CIDFont resource and
        // ends the CIDFont and CIDInit dictionaries, i.e.
        //   /GlyphData data def CIDFontName currentdict /CIDFont defineresource pop end end
        $vm->op('StartData', static function () use ($vm): void {
            $count = $vm->popInt();
            $type = $vm->pop();
            $mode = $type instanceof PsString ? $type->value() : ($type instanceof PsName ? $type->name : throw new PsError('typecheck'));
            if ($count < 0) {
                throw new PsError('rangecheck');
            }
            if ($count > $vm->limits->stringLength) {
                throw new PsError('limitcheck', 'CIDFont data too long');
            }
            if (count($vm->d) < 5) {
                throw new PsError('dictstackunderflow');
            }
            $font = $vm->currentDict();
            $name = $font->vals['CIDFontName'] ?? throw new PsError('invalidfont', 'StartData without CIDFontName');
            $f = $vm->currentFile() ?? throw new PsError('ioerror');
            $data = match ($mode) {
                'Hex' => FileOps::readHex($f, $count),
                'Binary' => $f->read($count),
                default => throw new PsError('rangecheck', 'StartData type ' . $mode),
            };
            if (strlen($data) < $count) {
                throw new PsError('ioerror', 'CIDFont data ends early');
            }
            $vm->dictPut($font, PsName::lit('GlyphData'), $vm->newString($data));
            FontOps::definedByProgram($vm, $name);
            self::define($vm, $name, $font, 'CIDFont');
            array_pop($vm->d);
            array_pop($vm->d);
        }, $d);
        $d->access = Access::READ_ONLY;

        return $d;
    }
}
