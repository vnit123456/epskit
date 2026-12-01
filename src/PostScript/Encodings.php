<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * StandardEncoding and ISOLatin1Encoding (PostScript Language Reference, appendix E).
 */
final class Encodings
{
    /** @return list<string> 256 glyph names */
    public static function standard(): array
    {
        $e = array_fill(0, 256, '.notdef');
        self::ascii($e);
        $e[39] = 'quoteright';
        $e[96] = 'quoteleft';
        $high = [
            161 => 'exclamdown', 162 => 'cent', 163 => 'sterling', 164 => 'fraction', 165 => 'yen', 166 => 'florin',
            167 => 'section', 168 => 'currency', 169 => 'quotesingle', 170 => 'quotedblleft', 171 => 'guillemotleft',
            172 => 'guilsinglleft', 173 => 'guilsinglright', 174 => 'fi', 175 => 'fl', 177 => 'endash', 178 => 'dagger',
            179 => 'daggerdbl', 180 => 'periodcentered', 182 => 'paragraph', 183 => 'bullet', 184 => 'quotesinglbase',
            185 => 'quotedblbase', 186 => 'quotedblright', 187 => 'guillemotright', 188 => 'ellipsis', 189 => 'perthousand',
            191 => 'questiondown', 193 => 'grave', 194 => 'acute', 195 => 'circumflex', 196 => 'tilde', 197 => 'macron',
            198 => 'breve', 199 => 'dotaccent', 200 => 'dieresis', 202 => 'ring', 203 => 'cedilla', 205 => 'hungarumlaut',
            206 => 'ogonek', 207 => 'caron', 208 => 'emdash', 225 => 'AE', 227 => 'ordfeminine', 232 => 'Lslash',
            233 => 'Oslash', 234 => 'OE', 235 => 'ordmasculine', 241 => 'ae', 245 => 'dotlessi', 248 => 'lslash',
            249 => 'oslash', 250 => 'oe', 251 => 'germandbls',
        ];
        foreach ($high as $code => $name) {
            $e[$code] = $name;
        }

        return $e;
    }

    /** @return list<string> 256 glyph names */
    public static function isoLatin1(): array
    {
        $e = array_fill(0, 256, '.notdef');
        self::ascii($e);
        $e[39] = 'quoteright';
        $e[45] = 'minus';
        $e[96] = 'quoteleft';
        $accents = [144 => 'dotlessi', 145 => 'grave', 146 => 'acute', 147 => 'circumflex', 148 => 'tilde', 149 => 'macron',
            150 => 'breve', 151 => 'dotaccent', 152 => 'dieresis', 154 => 'ring', 155 => 'cedilla', 157 => 'hungarumlaut',
            158 => 'ogonek', 159 => 'caron'];
        foreach ($accents as $code => $name) {
            $e[$code] = $name;
        }
        $latin = ['space', 'exclamdown', 'cent', 'sterling', 'currency', 'yen', 'brokenbar', 'section', 'dieresis', 'copyright',
            'ordfeminine', 'guillemotleft', 'logicalnot', 'hyphen', 'registered', 'macron', 'degree', 'plusminus', 'twosuperior',
            'threesuperior', 'acute', 'mu', 'paragraph', 'periodcentered', 'cedilla', 'onesuperior', 'ordmasculine',
            'guillemotright', 'onequarter', 'onehalf', 'threequarters', 'questiondown', 'Agrave', 'Aacute', 'Acircumflex',
            'Atilde', 'Adieresis', 'Aring', 'AE', 'Ccedilla', 'Egrave', 'Eacute', 'Ecircumflex', 'Edieresis', 'Igrave',
            'Iacute', 'Icircumflex', 'Idieresis', 'Eth', 'Ntilde', 'Ograve', 'Oacute', 'Ocircumflex', 'Otilde', 'Odieresis',
            'multiply', 'Oslash', 'Ugrave', 'Uacute', 'Ucircumflex', 'Udieresis', 'Yacute', 'Thorn', 'germandbls', 'agrave',
            'aacute', 'acircumflex', 'atilde', 'adieresis', 'aring', 'ae', 'ccedilla', 'egrave', 'eacute', 'ecircumflex',
            'edieresis', 'igrave', 'iacute', 'icircumflex', 'idieresis', 'eth', 'ntilde', 'ograve', 'oacute', 'ocircumflex',
            'otilde', 'odieresis', 'divide', 'oslash', 'ugrave', 'uacute', 'ucircumflex', 'udieresis', 'yacute', 'thorn',
            'ydieresis'];
        foreach ($latin as $i => $name) {
            $e[160 + $i] = $name;
        }

        return $e;
    }

    /** @param array<int, string> $e */
    private static function ascii(array &$e): void
    {
        $names = ['space', 'exclam', 'quotedbl', 'numbersign', 'dollar', 'percent', 'ampersand', 'quotesingle', 'parenleft',
            'parenright', 'asterisk', 'plus', 'comma', 'hyphen', 'period', 'slash', 'zero', 'one', 'two', 'three', 'four',
            'five', 'six', 'seven', 'eight', 'nine', 'colon', 'semicolon', 'less', 'equal', 'greater', 'question', 'at'];
        foreach ($names as $i => $n) {
            $e[32 + $i] = $n;
        }
        for ($c = 65; $c <= 90; $c++) {
            $e[$c] = chr($c);
            $e[$c + 32] = chr($c + 32);
        }
        $e[91] = 'bracketleft';
        $e[92] = 'backslash';
        $e[93] = 'bracketright';
        $e[94] = 'asciicircum';
        $e[95] = 'underscore';
        $e[96] = 'grave';
        $e[123] = 'braceleft';
        $e[124] = 'bar';
        $e[125] = 'braceright';
        $e[126] = 'asciitilde';
    }
}
