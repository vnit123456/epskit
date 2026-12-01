<?php

declare(strict_types=1);

namespace Epskit\PostScript\Ops;

use Epskit\PostScript\Access;
use Epskit\PostScript\Encodings;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\LoopFrame;
use Epskit\PostScript\PsArray;
use Epskit\PostScript\PsDict;
use Epskit\PostScript\PsError;
use Epskit\PostScript\PsFontId;
use Epskit\PostScript\PsName;
use Epskit\PostScript\PsString;

/**
 * Font operators (PLRM 5 and 8.1). Fonts are defined, found, scaled and selected; glyph rendering comes
 * with the PDF writer, so text operators currently only check their operands.
 * Missing fonts are replaced by a placeholder font (and reported in warnings).
 */
final class FontOps
{
    public static function install(Interpreter $vm): void
    {
        $vm->global = true;
        $std = $vm->newArray(array_map([PsName::class, 'lit'], Encodings::standard()));
        $iso = $vm->newArray(array_map([PsName::class, 'lit'], Encodings::isoLatin1()));
        $vm->global = false;
        $std->access = Access::READ_ONLY;
        $iso->access = Access::READ_ONLY;
        $vm->systemdict->vals['StandardEncoding'] = $std;
        $vm->systemdict->vals['ISOLatin1Encoding'] = $iso;

        $vm->op('definefont', static function () use ($vm): void {
            $font = $vm->popDict();
            $key = $vm->pop();
            $vm->push(self::defineFont($vm, $key, $font));
        });
        $vm->op('undefinefont', static function () use ($vm): void {
            $key = $vm->pop();
            foreach ([$vm->fontDirectory, $vm->globalFontDirectory] as $dir) {
                unset($dir->vals[Interpreter::key($key)]);
            }
        });
        $vm->op('findfont', static function () use ($vm): void {
            $vm->push(self::findFont($vm, $vm->pop()));
        });
        $vm->op('scalefont', static function () use ($vm): void {
            $s = $vm->popFloat();
            $font = $vm->popDict();
            $vm->push(self::makeFont($vm, $font, [$s, 0.0, 0.0, $s, 0.0, 0.0]));
        });
        $vm->op('makefont', static function () use ($vm): void {
            $m = $vm->popMatrix();
            $font = $vm->popDict();
            $vm->push(self::makeFont($vm, $font, $m));
        });
        $vm->op('setfont', static function () use ($vm): void {
            $vm->gs->font = $vm->popDict();
        });
        $vm->op('selectfont', static function () use ($vm): void {
            $top = $vm->pop();
            $font = self::findFont($vm, $vm->pop());
            if ($top instanceof PsArray) {
                $m = $vm->matrixValues($top);
            } elseif (is_int($top) || is_float($top)) {
                $m = [(float) $top, 0.0, 0.0, (float) $top, 0.0, 0.0];
            } else {
                throw new PsError('typecheck');
            }
            $vm->gs->font = self::makeFont($vm, $font, $m);
        });
        $vm->op('currentfont', static function () use ($vm): void {
            $vm->push($vm->gs->font ?? self::findFont($vm, PsName::lit('Courier')));
        });
        $vm->op('rootfont', static function () use ($vm): void {
            $vm->push($vm->gs->font ?? self::findFont($vm, PsName::lit('Courier')));
        });
        $vm->op('composefont', static function () use ($vm): void {
            $fonts = $vm->popArray();
            $cmap = $vm->pop();
            $key = $vm->pop();
            if (!$cmap instanceof PsDict) {
                $cmap = ResourceOps::find($vm, $cmap, 'CMap');
            }
            $desc = [];
            foreach ($fonts->items() as $f) {
                if ($f instanceof PsDict) {
                    $desc[] = $f;
                } else {
                    $r = ResourceOps::tryFind($vm, $f, 'CIDFont') ?? self::findFont($vm, $f);
                    $desc[] = $r;
                }
            }
            $d = $vm->newDict(8);
            $d->vals = [
                'FontType' => 0, 'FMapType' => 9, 'CMap' => $cmap, 'FDepVector' => $vm->newArray($desc),
                'Encoding' => $vm->newArray(array_keys($desc)), 'FontMatrix' => $vm->newArray([1.0, 0.0, 0.0, 1.0, 0.0, 0.0]),
                'FontName' => $key instanceof PsName ? $key : PsName::lit(Interpreter::key($key)),
            ];
            $vm->push(self::defineFont($vm, $key, $d));
        });

        // Text painting: operands are checked; glyphs are not drawn yet.
        $vm->op('show', static function () use ($vm): void {
            $vm->popString();
            self::needPoint($vm);
        });
        $vm->op('ashow', static function () use ($vm): void {
            $vm->popString();
            $vm->popNum();
            $vm->popNum();
            self::needPoint($vm);
        });
        $vm->op('widthshow', static function () use ($vm): void {
            $vm->popString();
            $vm->popInt();
            $vm->popNum();
            $vm->popNum();
            self::needPoint($vm);
        });
        $vm->op('awidthshow', static function () use ($vm): void {
            $vm->popString();
            $vm->popNum();
            $vm->popNum();
            $vm->popInt();
            $vm->popNum();
            $vm->popNum();
            self::needPoint($vm);
        });
        foreach (['xshow', 'yshow', 'xyshow'] as $name) {
            $vm->op($name, static function () use ($vm): void {
                $vm->pop();
                $vm->popString();
                self::needPoint($vm);
            });
        }
        $vm->op('glyphshow', static function () use ($vm): void {
            $vm->pop();
            self::needPoint($vm);
        });
        $vm->op('stringwidth', static function () use ($vm): void {
            $s = $vm->popString();
            $font = $vm->gs->font;
            $size = 1.0;
            if ($font !== null && ($fm = $font->vals['FontMatrix'] ?? null) instanceof PsArray && $fm->len === 6) {
                $size = abs((float) $fm->get(0)) * 1000;
            }
            // Placeholder metrics (half an em per character, in user space) until fonts are rendered.
            $vm->push($s->len * 0.5 * $size);
            $vm->push(0.0);
        });
        $vm->op('cshow', static function () use ($vm): void {
            $s = $vm->popString();
            $proc = $vm->popProc();
            $entries = [];
            for ($i = 0; $i < $s->len; $i++) {
                $entries[] = [[$s->byteAt($i), 0.0, 0.0], 0];
            }
            $vm->pushFrame(new LoopFrame(LoopFrame::FORALL_LIST, $proc, $entries, null));
        });
        $vm->op('kshow', static function () use ($vm): void {
            $s = $vm->popString();
            $proc = $vm->popProc();
            self::needPoint($vm);
            $entries = [];
            for ($i = 0; $i + 1 < $s->len; $i++) {
                $entries[] = [[$s->byteAt($i), $s->byteAt($i + 1)], 0];
            }
            $vm->pushFrame(new LoopFrame(LoopFrame::FORALL_LIST, $proc, $entries, null));
        });
        $vm->op('setcachedevice', static function () use ($vm): void {
            for ($i = 0; $i < 6; $i++) {
                $vm->popNum();
            }
        });
        $vm->op('setcachedevice2', static function () use ($vm): void {
            for ($i = 0; $i < 10; $i++) {
                $vm->popNum();
            }
        });
        $vm->op('setcharwidth', static function () use ($vm): void {
            $vm->popNum();
            $vm->popNum();
        });
        $vm->op('findencoding', static function () use ($vm): void {
            $vm->push(ResourceOps::find($vm, $vm->pop(), 'Encoding'));
        });
    }

    private static function needPoint(Interpreter $vm): void
    {
        if ($vm->gs->point === null) {
            throw new PsError('nocurrentpoint');
        }
        if ($vm->gs->font === null) {
            throw new PsError('invalidfont');
        }
    }

    public static function defineFont(Interpreter $vm, mixed $key, PsDict $font): PsDict
    {
        $type = $font->vals['FontType'] ?? null;
        if (!is_int($type)) {
            throw new PsError('invalidfont', 'no FontType');
        }
        $isCid = isset($font->vals['CIDFontType']);
        if (!$isCid && !($font->vals['FontMatrix'] ?? null) instanceof PsArray) {
            throw new PsError('invalidfont', 'no FontMatrix');
        }
        if (!isset($font->vals['FID'])) {
            if ($font->access < Access::UNLIMITED) {
                throw new PsError('invalidfont');
            }
            $vm->dictPut($font, PsName::lit('FID'), new PsFontId());
        }
        $font->access = Access::READ_ONLY;
        $dir = $font->global ? $vm->globalFontDirectory : $vm->fontDirectory;
        $saved = $dir->access;
        $dir->access = Access::UNLIMITED;
        $vm->dictPut($dir, $key, $font);
        $dir->access = $saved;

        return $font;
    }

    public static function findFont(Interpreter $vm, mixed $key): PsDict
    {
        $k = Interpreter::key($key);
        $font = $vm->fontDirectory->vals[$k] ?? $vm->globalFontDirectory->vals[$k] ?? null;
        if ($font instanceof PsDict) {
            return $font;
        }
        $vm->warnings['font:' . $k] = 'font substituted: ' . $k;

        return self::defineFont($vm, $key, self::placeholder($vm, $k));
    }

    /** A Type 3 font without glyphs, standing in for a font that is not available. */
    private static function placeholder(Interpreter $vm, string $name): PsDict
    {
        $saved = $vm->global;
        $vm->global = true;
        $d = $vm->newDict(12);
        $d->vals = [
            'FontType' => 3,
            'FontName' => PsName::lit($name),
            'FontMatrix' => $vm->newArray([0.001, 0.0, 0.0, 0.001, 0.0, 0.0]),
            'FontBBox' => $vm->newArray([0, -200, 1000, 800]),
            'Encoding' => $vm->systemdict->vals['StandardEncoding'],
            'PaintType' => 0,
            'BuildGlyph' => $vm->newProc([PsName::exe('pop'), PsName::exe('pop')]),
            'BuildChar' => $vm->newProc([PsName::exe('pop'), PsName::exe('pop')]),
            'CharStrings' => $vm->newDict(1),
            'Substituted' => true,
        ];
        $vm->global = $saved;

        return $d;
    }

    /** makefont: a copy of the font whose FontMatrix is FontMatrix × $m. */
    public static function makeFont(Interpreter $vm, PsDict $font, array $m): PsDict
    {
        $fm = $font->vals['FontMatrix'] ?? null;
        $base = $fm instanceof PsArray && $fm->len === 6 ? $vm->matrixValues($fm) : [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $copy = $vm->newDict(count($font->vals));
        $copy->vals = $font->vals;
        $copy->keyObjs = $font->keyObjs;
        $copy->vals['FontMatrix'] = $vm->newArray(GraphicsOps::multiply($base, $m));
        $copy->access = Access::READ_ONLY;

        return $copy;
    }
}
