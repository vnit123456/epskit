<?php

declare(strict_types=1);

namespace Epskit\PostScript\Ops;

use Epskit\PostScript\Access;
use Epskit\PostScript\Encodings;
use Epskit\PostScript\Fonts\OpenTypeFont;
use Epskit\PostScript\Fonts\SubstituteFonts;
use Epskit\PostScript\Fonts\Text;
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
            self::definedByProgram($vm, $key);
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
            self::definedByProgram($vm, $key);
            $vm->push(self::compose($vm, $key, $cmap, $desc));
        });

        // Text painting (Text renders Type 1 and Type 3 glyphs as filled outlines).
        $vm->op('show', static function () use ($vm): void {
            $s = $vm->popString();
            Text::show($vm, $s->value(), Text::PAINT);
        });
        $vm->op('ashow', static function () use ($vm): void {
            $s = $vm->popString();
            $ay = $vm->popFloat();
            $ax = $vm->popFloat();
            Text::show($vm, $s->value(), Text::PAINT, ['ax' => $ax, 'ay' => $ay]);
        });
        $vm->op('widthshow', static function () use ($vm): void {
            $s = $vm->popString();
            $char = $vm->popInt();
            $cy = $vm->popFloat();
            $cx = $vm->popFloat();
            Text::show($vm, $s->value(), Text::PAINT, ['cx' => $cx, 'cy' => $cy, 'char' => $char]);
        });
        $vm->op('awidthshow', static function () use ($vm): void {
            $s = $vm->popString();
            $ay = $vm->popFloat();
            $ax = $vm->popFloat();
            $char = $vm->popInt();
            $cy = $vm->popFloat();
            $cx = $vm->popFloat();
            Text::show($vm, $s->value(), Text::PAINT, ['ax' => $ax, 'ay' => $ay, 'cx' => $cx, 'cy' => $cy, 'char' => $char]);
        });
        foreach (['xshow' => 'x', 'yshow' => 'y', 'xyshow' => 'xy'] as $name => $axes) {
            $vm->op($name, static function () use ($vm, $axes): void {
                $nums = self::numbers($vm, $vm->pop());
                $s = $vm->popString();
                $disp = [];
                if ($axes === 'xy') {
                    for ($i = 0; $i + 1 < count($nums); $i += 2) {
                        $disp[] = [$nums[$i], $nums[$i + 1]];
                    }
                } else {
                    foreach ($nums as $n) {
                        $disp[] = $axes === 'x' ? [$n, 0.0] : [0.0, $n];
                    }
                }
                Text::show($vm, $s->value(), Text::PAINT, ['xshow' => $disp]);
            });
        }
        $vm->op('glyphshow', static function () use ($vm): void {
            $g = $vm->pop();
            $sel = $g instanceof PsName ? $g->name : (is_int($g) ? $g : throw new PsError('typecheck'));
            Text::show($vm, '', Text::PAINT, ['glyphs' => [$sel]]);
        });
        $vm->op('stringwidth', static function () use ($vm): void {
            $s = $vm->popString();
            [$wx, $wy] = Text::show($vm, $s->value(), Text::MEASURE);
            $vm->push($wx);
            $vm->push($wy);
        });
        $vm->op('charpath', static function () use ($vm): void {
            $vm->popBool();
            $s = $vm->popString();
            Text::show($vm, $s->value(), Text::PATH);
        });
        $vm->op('cshow', static function () use ($vm): void {
            $s = $vm->popString();
            $proc = $vm->popProc();
            if ($vm->gs->font === null) {
                throw new PsError('invalidfont');
            }
            $entries = [];
            foreach (Text::split($vm, $s->value()) as [$code, $bytes]) {
                [$wx, $wy] = Text::charWidth($vm, $bytes);
                $entries[] = [[$code, $wx, $wy], 0];
            }
            $vm->pushFrame(new LoopFrame(LoopFrame::FORALL_LIST, $proc, $entries, null));
        });
        $vm->op('kshow', static function () use ($vm): void {
            $s = $vm->popString();
            $proc = $vm->popProc();
            $bytes = $s->value();
            for ($i = 0; $i < strlen($bytes); $i++) {
                Text::show($vm, $bytes[$i], Text::PAINT);
                if ($i + 1 < strlen($bytes)) {
                    $vm->push(ord($bytes[$i]));
                    $vm->push(ord($bytes[$i + 1]));
                    $vm->callProc($proc);
                }
            }
        });
        $vm->op('setcachedevice', static function () use ($vm): void {
            for ($i = 0; $i < 4; $i++) {
                $vm->popNum();
            }
            $wy = $vm->popFloat();
            $wx = $vm->popFloat();
            $vm->charWidth = [$wx, $wy];
        });
        $vm->op('setcachedevice2', static function () use ($vm): void {
            for ($i = 0; $i < 8; $i++) {
                $vm->popNum();
            }
            $wy = $vm->popFloat();
            $wx = $vm->popFloat();
            $vm->charWidth = [$wx, $wy];
        });
        $vm->op('setcharwidth', static function () use ($vm): void {
            $wy = $vm->popFloat();
            $wx = $vm->popFloat();
            $vm->charWidth = [$wx, $wy];
        });
        $vm->op('findencoding', static function () use ($vm): void {
            $vm->push(ResourceOps::find($vm, $vm->pop(), 'Encoding'));
        });
    }

    /** Displacements for xshow / yshow / xyshow: an array of numbers. @return list<float> */
    private static function numbers(Interpreter $vm, mixed $v): array
    {
        if (!$v instanceof PsArray) {
            throw new PsError('typecheck', 'encoded number strings are not supported');
        }
        $out = [];
        foreach ($v->items() as $n) {
            if (!is_int($n) && !is_float($n)) {
                throw new PsError('typecheck');
            }
            $out[] = (float) $n;
        }

        return $out;
    }

    /**
     * The program defines a font under a name findfont substituted earlier (Illustrator looks a font up
     * first and defines the copy it embeds when it is not installed): the substitute is no longer used.
     */
    public static function definedByProgram(Interpreter $vm, mixed $key): void
    {
        unset($vm->warnings['font:' . Interpreter::key($key)]);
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

    /** A Type 0 font (FMapType 9) made of a CMap and CIDFonts or base fonts, as composefont defines it. */
    public static function compose(Interpreter $vm, mixed $key, PsDict $cmap, array $desc): PsDict
    {
        $d = $vm->newDict(8);
        $d->vals = [
            'FontType' => 0, 'FMapType' => 9, 'CMap' => $cmap, 'FDepVector' => $vm->newArray($desc),
            'Encoding' => $vm->newArray(array_keys($desc)), 'FontMatrix' => $vm->newArray([1.0, 0.0, 0.0, 1.0, 0.0, 0.0]),
            'FontName' => $key instanceof PsName ? $key : PsName::lit(Interpreter::key($key)),
        ];
        if (is_int($cmap->vals['WMode'] ?? null)) {
            $d->vals['WMode'] = $cmap->vals['WMode'];
        }

        return self::defineFont($vm, $key, $d);
    }

    public static function findFont(Interpreter $vm, mixed $key): PsDict
    {
        $k = Interpreter::key($key);
        $font = $vm->fontDirectory->vals[$k] ?? $vm->globalFontDirectory->vals[$k] ?? null;
        if ($font instanceof PsDict) {
            return $font;
        }
        $composite = self::composeByName($vm, $key, $k);
        if ($composite !== null) {
            return $composite;
        }
        $file = $vm->fontResources->baseFontFile($k);
        if ($file !== null) {
            try {
                $font = SubstituteFonts::create($vm, $k, OpenTypeFont::load($file));
                $vm->warnings['font:' . $k] = 'font substituted: ' . $k . ' (drawn with ' . basename($file) . ')';

                return self::defineFont($vm, $key, $font);
            } catch (\RuntimeException) {
                // unreadable font file: fall back to the placeholder
            }
        }
        $vm->warnings['font:' . $k] = 'font substituted: ' . $k;

        return self::defineFont($vm, $key, self::placeholder($vm, $k));
    }

    /**
     * A font name made of a CIDFont name and a CMap name ("KozGoPr6N-Regular-90ms-RKSJ-H") names the
     * composite of the two (PLRM 5.11.1). The CMap must be available (in the file or the configured
     * folders); the CIDFont is the file's own or the substitute for the CMap's character collection.
     */
    private static function composeByName(Interpreter $vm, mixed $key, string $name): ?PsDict
    {
        for ($i = strpos($name, '-'); $i !== false; $i = strpos($name, '-', $i + 1)) {
            $cmapName = substr($name, $i + 1);
            $cidName = substr($name, 0, $i);
            $cidFont = ResourceOps::tryFind($vm, PsName::lit($cidName), 'CIDFont');
            // Without the CIDFont, only horizontal / vertical encoding CMaps make a composite name:
            // "Times-Roman" is a base font, not the CIDFont "Times" with the CMap "Roman".
            if ($cmapName === '' || (!$cidFont instanceof PsDict && preg_match('/(?:^|-)[HV]$/D', $cmapName) !== 1)) {
                continue;
            }
            $cmap = ResourceOps::tryFind($vm, PsName::lit($cmapName), 'CMap');
            if (!$cmap instanceof PsDict) {
                continue;
            }
            if (!$cidFont instanceof PsDict) {
                $cidFont = ResourceOps::substituteCidFont($vm, $cidName, self::collection($cmap));
                if ($cidFont === null) {
                    return null;
                }
                $vm->warnings['font:' . $name] = $vm->warnings['font:' . $cidName];
                unset($vm->warnings['font:' . $cidName]);
                // A stand-in must not carry the name asked for: Illustrator's font set-up (?set) calls findfont
                // first and, when FontName matches, takes the font as installed and skips the copy embedded in
                // the file. With another name it defines the embedded font, which is then used.
                $font = self::compose($vm, $key, $cmap, [$cidFont]);
                $alias = PsName::lit($name . '.substitute');
                $font->vals['FontName'] = $alias;
                self::defineFont($vm, $alias, $font);

                return $font;
            }

            return self::compose($vm, $key, $cmap, [$cidFont]);
        }

        return null;
    }

    /** "Registry-Ordering" of a CMap, or null for Identity and unknown collections. */
    private static function collection(PsDict $cmap): ?string
    {
        $info = $cmap->vals['CIDSystemInfo'] ?? null;
        if ($info instanceof PsArray && $info->len > 0) {
            $info = $info->get(0);
        }
        if (!$info instanceof PsDict) {
            return null;
        }
        $r = $info->vals['Registry'] ?? null;
        $o = $info->vals['Ordering'] ?? null;
        if (!$r instanceof PsString || !$o instanceof PsString || $o->value() === 'Identity') {
            return null;
        }

        return $r->value() . '-' . $o->value();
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
            'BuildGlyph' => $vm->newProc([PsName::exe('pop'), PsName::exe('pop'), 500, 0, PsName::exe('setcharwidth')]),
            'BuildChar' => $vm->newProc([PsName::exe('pop'), PsName::exe('pop'), 500, 0, PsName::exe('setcharwidth')]),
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
