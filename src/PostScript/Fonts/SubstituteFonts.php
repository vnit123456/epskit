<?php

declare(strict_types=1);

namespace Epskit\PostScript\Fonts;

use Epskit\PostScript\Interpreter;
use Epskit\PostScript\PsDict;
use Epskit\PostScript\PsName;

/**
 * Base fonts (Helvetica, Arial-BoldMT…) that a file uses without embedding them, drawn with a local
 * OpenType or TrueType font: glyph names → Unicode (GlyphNames) → the font's glyphs.
 *
 * The font dictionary looks like any other font to the program. Its CharStrings dictionary (empty) is the
 * key to the substitute font, so the copies that programs make to re-encode a font keep drawing.
 */
final class SubstituteFonts
{
    /** @var \WeakMap<PsDict, OpenTypeFont>|null CharStrings dictionary → font */
    private static ?\WeakMap $fonts = null;

    public static function create(Interpreter $vm, string $name, OpenTypeFont $font): PsDict
    {
        $saved = $vm->global;
        $vm->global = true;
        $charStrings = $vm->newDict(1);
        $d = $vm->newDict(12);
        $d->vals = [
            'FontType' => 42,
            'FontName' => PsName::lit($name),
            'FontMatrix' => $vm->newArray([0.001, 0.0, 0.0, 0.001, 0.0, 0.0]),
            'FontBBox' => $vm->newArray([-200, -300, 1200, 1000]),
            'Encoding' => $vm->systemdict->vals['StandardEncoding'],
            'PaintType' => 0,
            'CharStrings' => $charStrings,
            'Substituted' => true,
        ];
        $vm->global = $saved;
        self::$fonts ??= new \WeakMap();
        self::$fonts[$charStrings] = $font;

        return $d;
    }

    /**
     * The glyph for a glyph name in font units, with the matrix to the 1000-unit glyph space of the
     * font's FontMatrix; null when $font is not a substitute.
     *
     * @return array{path: list<array>, width: array{float, float}, matrix: array<int, float>}|null
     */
    public static function glyph(PsDict $font, string $name): ?array
    {
        $charStrings = $font->vals['CharStrings'] ?? null;
        if (self::$fonts === null || !$charStrings instanceof PsDict || !isset(self::$fonts[$charStrings])) {
            return null;
        }
        $ot = self::$fonts[$charStrings];
        $s = 1000.0 / $ot->unitsPerEm;
        if ($name === '.notdef') {
            return ['path' => [], 'width' => [0.0, 0.0], 'matrix' => [$s, 0.0, 0.0, $s, 0.0, 0.0]];
        }
        $u = GlyphNames::unicode($name);
        $gid = $u === null ? 0 : $ot->glyphForUnicode($u);

        return ['path' => $gid === 0 ? [] : $ot->outline($gid), 'width' => [(float) $ot->advance($gid), 0.0], 'matrix' => [$s, 0.0, 0.0, $s, 0.0, 0.0]];
    }
}
