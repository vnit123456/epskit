<?php

declare(strict_types=1);

namespace Epskit\PostScript\Fonts;

use Epskit\PostScript\Encodings;

/**
 * Unicode values of glyph names, for drawing a font's glyphs with a substitute font that is looked up by
 * Unicode: names of the Latin character sets (from the standard and ISO Latin-1 encodings, whose upper
 * half follows Unicode), the typographic symbols that are not in Latin-1, and "uniXXXX" / "uXXXX[XX]"
 * names. A suffix after a period ("a.sc") is ignored.
 */
final class GlyphNames
{
    /** Names whose code is not their position in ISOLatin1Encoding. */
    private const EXTRA = [
        'space' => 0x20, 'quotesingle' => 0x27, 'hyphen' => 0x2D, 'grave' => 0x60, 'nbspace' => 0xA0,
        'nonbreakingspace' => 0xA0, 'sfthyphen' => 0xAD, 'minus' => 0x2212, 'quoteleft' => 0x2018,
        'quoteright' => 0x2019, 'quotesinglbase' => 0x201A, 'quotedblleft' => 0x201C, 'quotedblright' => 0x201D,
        'quotedblbase' => 0x201E, 'guilsinglleft' => 0x2039, 'guilsinglright' => 0x203A, 'endash' => 0x2013,
        'emdash' => 0x2014, 'dagger' => 0x2020, 'daggerdbl' => 0x2021, 'bullet' => 0x2022, 'ellipsis' => 0x2026,
        'perthousand' => 0x2030, 'fraction' => 0x2044, 'florin' => 0x0192, 'fi' => 0xFB01, 'fl' => 0xFB02,
        'circumflex' => 0x02C6, 'tilde' => 0x02DC, 'breve' => 0x02D8, 'dotaccent' => 0x02D9, 'ring' => 0x02DA,
        'hungarumlaut' => 0x02DD, 'ogonek' => 0x02DB, 'caron' => 0x02C7, 'dotlessi' => 0x0131, 'Lslash' => 0x0141,
        'lslash' => 0x0142, 'OE' => 0x0152, 'oe' => 0x0153, 'Scaron' => 0x0160, 'scaron' => 0x0161,
        'Zcaron' => 0x017D, 'zcaron' => 0x017E, 'Ydieresis' => 0x0178, 'trademark' => 0x2122, 'Euro' => 0x20AC,
        'Delta' => 0x2206, 'Omega' => 0x2126, 'mu' => 0x00B5, 'pi' => 0x03C0, 'infinity' => 0x221E,
        'notequal' => 0x2260, 'lessequal' => 0x2264, 'greaterequal' => 0x2265, 'partialdiff' => 0x2202,
        'summation' => 0x2211, 'product' => 0x220F, 'integral' => 0x222B, 'radical' => 0x221A,
        'approxequal' => 0x2248, 'lozenge' => 0x25CA, 'apple' => 0xF8FF, 'Gbreve' => 0x011E, 'gbreve' => 0x011F,
        'Idotaccent' => 0x0130, 'Scedilla' => 0x015E, 'scedilla' => 0x015F, 'Cacute' => 0x0106, 'cacute' => 0x0107,
        'Ccaron' => 0x010C, 'ccaron' => 0x010D, 'dcroat' => 0x0111, 'Dcroat' => 0x0110, 'onesuperior' => 0xB9,
        'twosuperior' => 0xB2, 'threesuperior' => 0xB3, 'degree' => 0xB0, 'franc' => 0x20A3, 'Ohm' => 0x2126,
    ];

    /** @var array<string, int>|null */
    private static ?array $map = null;

    public static function unicode(string $name): ?int
    {
        $dot = strpos($name, '.');
        if ($dot !== false && $dot > 0) {
            $name = substr($name, 0, $dot);
        }
        if (preg_match('/^uni([0-9A-F]{4})$/D', $name, $m) === 1) {
            return (int) hexdec($m[1]);
        }
        if (preg_match('/^u([0-9A-F]{4,6})$/D', $name, $m) === 1) {
            return (int) hexdec($m[1]);
        }
        self::$map ??= self::build();

        return self::$map[$name] ?? null;
    }

    /** @return array<string, int> */
    private static function build(): array
    {
        $map = self::EXTRA;
        foreach (Encodings::isoLatin1() as $code => $name) {
            if ($name !== '.notdef' && (($code >= 0x21 && $code < 0x7F) || $code >= 0xA0)) {
                $map[$name] ??= $code;
            }
        }

        return $map;
    }
}
