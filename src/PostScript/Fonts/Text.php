<?php

declare(strict_types=1);

namespace Epskit\PostScript\Fonts;

use Epskit\PostScript\Interpreter;
use Epskit\PostScript\Ops\GraphicsOps;
use Epskit\PostScript\PsArray;
use Epskit\PostScript\PsDict;
use Epskit\PostScript\PsError;
use Epskit\PostScript\PsName;

/**
 * Text painting (PLRM 5.1–5.7, 5.10–5.11): maps character codes to glyphs, gets each glyph's outline and
 * width, and paints the outlines as filled paths (so the PDF needs no fonts).
 *
 *  - Type 1 fonts: outlines from the charstrings (Type1Glyphs);
 *  - Type 3 fonts and CIDFontType 1: BuildGlyph / BuildChar run with the glyph space mapped to the
 *    current point;
 *  - Type 0 fonts with a CMap (FMapType 9): codes → CIDs → glyphs of the descendant CIDFont
 *    (CIDFontType 0 via CidFonts), in horizontal or vertical writing mode;
 *  - other font types are measured with placeholder metrics and reported as not rendered.
 */
final class Text
{
    public const PAINT = 'paint';
    public const PATH = 'path';
    public const MEASURE = 'measure';

    private const IDENTITY = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
    private const MILLI = [0.001, 0.0, 0.0, 0.001, 0.0, 0.0];

    /**
     * Shows (or measures, or adds to the path) a string with the current font.
     *
     * @param array{xshow?: list<array{float, float}>, ax?: float, ay?: float, cx?: float, cy?: float, char?: int, glyphs?: list<string|int>} $opt
     *        xshow: per-character user-space displacements replacing the widths; ax/ay: added to every
     *        width; cx/cy: added after each occurrence of char; glyphs: glyph names (or CIDs) instead of codes
     * @return array{float, float} total advance in user space
     */
    public static function show(Interpreter $vm, string $bytes, string $mode, array $opt = []): array
    {
        $gs = $vm->gs;
        $font = $gs->font ?? throw new PsError('invalidfont');
        $cp = $gs->point;
        if ($cp === null) {
            if ($mode !== self::MEASURE) {
                throw new PsError('nocurrentpoint');
            }
            $cp = [0.0, 0.0];
        }
        $ctm = $gs->ctm;
        $chars = self::characters($vm, $font, $bytes, $opt['glyphs'] ?? null);
        if (isset($opt['xshow']) && count($opt['xshow']) < count($chars)) {
            throw new PsError('rangecheck');
        }
        $vertical = self::writingMode($vm, $font) === 1;
        $outline = [];
        $total = [0.0, 0.0];

        foreach ($chars as $i => [$code, $leaf, $sel, $fm]) {
            if (self::isType3($leaf)) {
                $width = self::type3($vm, $leaf, $fm, $code, $sel, $cp, $mode === self::PAINT);
            } else {
                $g = self::outline($vm, $leaf, $sel);
                if ($g === null) {
                    $g = ['path' => [], 'width' => [500.0, 0.0], 'matrix' => isset($leaf->vals['CIDFontType']) ? self::MILLI : self::IDENTITY];
                    if ($mode !== self::MEASURE) {
                        self::warnUnsupported($vm, $leaf);
                    }
                }
                $m = GraphicsOps::multiply($g['matrix'], $fm); // glyph space → user space
                $offset = [0.0, 0.0];
                if ($vertical) {
                    [$w1, $v] = self::verticalMetrics($vm, $leaf, $sel, $g);
                    $width = GraphicsOps::dtransform($m, $w1[0], $w1[1]);
                    $offset = GraphicsOps::dtransform($ctm, ...GraphicsOps::dtransform($m, -$v[0], -$v[1]));
                } else {
                    $width = GraphicsOps::dtransform($m, $g['width'][0], $g['width'][1]);
                }
                if ($mode !== self::MEASURE && $g['path'] !== []) {
                    $dm = GraphicsOps::multiply($m, [$ctm[0], $ctm[1], $ctm[2], $ctm[3], 0.0, 0.0]);
                    $dm[4] += $cp[0] + $offset[0];
                    $dm[5] += $cp[1] + $offset[1];
                    foreach ($g['path'] as $seg) {
                        for ($k = 1; $k + 1 < count($seg); $k += 2) {
                            [$seg[$k], $seg[$k + 1]] = GraphicsOps::transform($dm, $seg[$k], $seg[$k + 1]);
                        }
                        $outline[] = $seg;
                    }
                }
            }
            if (isset($opt['xshow'])) {
                $adv = $opt['xshow'][$i] ?? [0.0, 0.0];
            } else {
                $adv = [$width[0] + ($opt['ax'] ?? 0.0), $width[1] + ($opt['ay'] ?? 0.0)];
                if (isset($opt['char']) && $code === $opt['char']) {
                    $adv[0] += $opt['cx'] ?? 0.0;
                    $adv[1] += $opt['cy'] ?? 0.0;
                }
            }
            [$dx, $dy] = GraphicsOps::dtransform($ctm, $adv[0], $adv[1]);
            $cp = [$cp[0] + $dx, $cp[1] + $dy];
            $total = [$total[0] + $adv[0], $total[1] + $adv[1]];
        }

        if ($mode === self::PAINT && $outline !== []) {
            $tmp = $gs->copy();
            $tmp->path = $outline;
            $vm->device->fill($tmp, false);
        } elseif ($mode === self::PATH) {
            foreach ($outline as $seg) {
                if ($seg[0] === 'm' && $gs->path !== [] && end($gs->path)[0] === 'm') {
                    array_pop($gs->path); // consecutive movetos: the last one wins
                }
                $gs->path[] = $seg;
            }
        }
        if ($mode !== self::MEASURE) {
            $gs->point = $cp;
            if ($mode === self::PATH && $outline !== []) {
                $gs->subpathStart = $cp;
            }
        }

        return $total;
    }

    /**
     * The characters of a string in the current font, for cshow: code and the bytes that encode it
     * (one byte per character in base fonts, CMap codes in composite fonts).
     *
     * @return list<array{int, string}>
     */
    public static function split(Interpreter $vm, string $bytes): array
    {
        $font = $vm->gs->font ?? throw new PsError('invalidfont');
        if (($font->vals['FontType'] ?? 1) !== 0 || ($font->vals['FMapType'] ?? null) !== 9) {
            return array_map(static fn (string $b): array => [ord($b), $b], $bytes === '' ? [] : str_split($bytes));
        }
        $out = [];
        $pos = 0;
        foreach (CMap::ofFont($vm, $font)->decode($bytes) as [$code, , $len]) {
            $out[] = [$code, substr($bytes, $pos, $len)];
            $pos += $len;
        }

        return $out;
    }

    /** Width of one character in user space, for cshow. @return array{float, float} */
    public static function charWidth(Interpreter $vm, string $bytes): array
    {
        return self::show($vm, $bytes, self::MEASURE);
    }

    /** @return array{float, float, float, float, float, float} */
    public static function fontMatrix(Interpreter $vm, PsDict $font): array
    {
        $fm = $font->vals['FontMatrix'] ?? null;
        if ($fm instanceof PsArray && $fm->len === 6) {
            return $vm->matrixValues($fm);
        }

        return isset($font->vals['CIDFontType']) || ($font->vals['FontType'] ?? null) === 0 ? self::IDENTITY : self::MILLI;
    }

    /**
     * The characters of a string: code, the font that draws it, the glyph selector (glyph name or CID)
     * and the matrix from that font's text space to user space.
     *
     * @param list<string|int>|null $glyphs
     * @return list<array{int, PsDict, string|int, array}>
     */
    private static function characters(Interpreter $vm, PsDict $font, string $bytes, ?array $glyphs): array
    {
        $fm = self::fontMatrix($vm, $font);
        $cid = isset($font->vals['CIDFontType']);
        if ($glyphs !== null) {
            return array_map(static fn ($g): array => [-1, $font, $cid || !is_int($g) ? $g : (string) $g, $fm], $glyphs);
        }
        $out = [];
        if (($font->vals['FontType'] ?? 1) !== 0) {
            $encoding = $font->vals['Encoding'] ?? null;
            for ($i = 0, $n = strlen($bytes); $i < $n; $i++) {
                $code = ord($bytes[$i]);
                $out[] = [$code, $font, $cid ? $code : self::glyphName($encoding, $code), $fm];
            }

            return $out;
        }

        $vector = $font->vals['FDepVector'] ?? null;
        if (($font->vals['FMapType'] ?? null) !== 9 || !$vector instanceof PsArray) {
            $vm->warnings['fmaptype'] = 'composite fonts without a CMap are not drawn yet';
            for ($i = 0, $n = strlen($bytes); $i < $n; $i++) {
                $out[] = [ord($bytes[$i]), $font, ord($bytes[$i]), $fm];
            }

            return $out;
        }
        $encoding = $font->vals['Encoding'] ?? null;
        $index = $encoding instanceof PsArray && $encoding->len > 0 && is_int($encoding->get(0)) ? $encoding->get(0) : 0;
        $desc = $index >= 0 && $index < $vector->len ? $vector->get($index) : null;
        if (!$desc instanceof PsDict) {
            throw new PsError('invalidfont', 'Type 0 font without a descendant font');
        }
        $dfm = GraphicsOps::multiply(self::fontMatrix($vm, $desc), $fm);
        $descCid = isset($desc->vals['CIDFontType']);
        $descEncoding = $desc->vals['Encoding'] ?? null;
        foreach (CMap::ofFont($vm, $font)->decode($bytes) as [$code, $c]) {
            $out[] = [$code, $desc, $descCid ? $c : self::glyphName($descEncoding, $c & 0xFF), $dfm];
        }

        return $out;
    }

    private static function writingMode(Interpreter $vm, PsDict $font): int
    {
        $w = $font->vals['WMode'] ?? null;
        if (is_int($w)) {
            return $w;
        }
        if (($font->vals['FontType'] ?? null) === 0 && ($font->vals['FMapType'] ?? null) === 9) {
            return CMap::ofFont($vm, $font)->wmode;
        }

        return 0;
    }

    private static function isType3(PsDict $font): bool
    {
        return isset($font->vals['CIDFontType']) ? $font->vals['CIDFontType'] === 1 : ($font->vals['FontType'] ?? 1) === 3;
    }

    /**
     * Outline of one glyph in glyph space, its advance width (writing mode 0) and the matrix from glyph
     * space to the font's text space; null when the font type is not supported.
     *
     * @return array{path: list<array>, width: array{float, float}, matrix: array}|null
     */
    private static function outline(Interpreter $vm, PsDict $font, string|int $sel): ?array
    {
        if (!isset($font->vals['CIDFontType'])) {
            $sub = SubstituteFonts::glyph($font, is_int($sel) ? (string) $sel : $sel);
            if ($sub !== null) {
                return $sub;
            }
        }
        if (isset($font->vals['CIDFontType'])) {
            if ($font->vals['CIDFontType'] === 0 && is_int($sel)) {
                return CidFonts::glyph($vm, $font, $sel);
            }

            return null;
        }
        if (($font->vals['FontType'] ?? 1) === 1) {
            $name = is_int($sel) ? (string) $sel : $sel;
            $g = Type1Glyphs::glyph($vm, $font, $name) ?? Type1Glyphs::glyph($vm, $font, '.notdef');

            return $g === null ? null : $g + ['matrix' => self::IDENTITY];
        }

        return null;
    }

    private static function warnUnsupported(Interpreter $vm, PsDict $font): void
    {
        if (isset($font->vals['CIDFontType'])) {
            $t = $font->vals['CIDFontType'];
            $vm->warnings['cidfonttype' . (is_int($t) ? $t : '?')] = 'text in CIDFontType ' . (is_int($t) ? $t : '?') . ' fonts is not drawn yet';

            return;
        }
        $type = $font->vals['FontType'] ?? 1;
        $vm->warnings['fonttype' . (is_int($type) ? $type : '?')] = 'text in FontType ' . (is_int($type) ? $type : '?') . ' fonts is not drawn yet';
    }

    /**
     * Writing mode 1 metrics in glyph space (PLRM 5.4): the advance w1 and the vector v from the mode 0
     * origin to the mode 1 origin, from Metrics2, CDevProc or the defaults (0, -1 em) and (w0x / 2, 0.88 em).
     *
     * @param array{path: list<array>, width: array{float, float}, matrix: array} $g
     * @return array{array{float, float}, array{float, float}}
     */
    private static function verticalMetrics(Interpreter $vm, PsDict $font, string|int $sel, array $g): array
    {
        $em = abs($g['matrix'][3]) > 1e-9 ? 1.0 / abs($g['matrix'][3]) : 1000.0;
        [$w0x, $w0y] = $g['width'];
        $w1 = [0.0, -$em];
        $v = [$w0x / 2, 0.88 * $em];
        $metrics2 = $font->vals['Metrics2'] ?? null;
        if ($metrics2 instanceof PsDict) {
            $e = $vm->dictGet($metrics2, is_int($sel) ? $sel : PsName::lit($sel));
            if ($e instanceof PsArray && $e->len === 4) {
                $n = array_map(static fn ($x): float => is_int($x) || is_float($x) ? (float) $x : 0.0, $e->items());

                return [[$n[0], $n[1]], [$n[2], $n[3]]];
            }
        }
        $proc = $font->vals['CDevProc'] ?? null;
        if ($proc instanceof PsArray && $proc->exec) {
            $box = self::bbox($g['path']);
            $depth = count($vm->o);
            foreach ([$w0x, $w0y, $box[0], $box[1], $box[2], $box[3], $w1[0], $w1[1], $v[0], $v[1]] as $x) {
                $vm->push($x);
            }
            $vm->push(is_int($sel) ? $sel : PsName::lit($sel));
            $vm->callProc($proc);
            if (count($vm->o) - $depth >= 10) {
                $r = array_splice($vm->o, count($vm->o) - 10);
                $r = array_map(static fn ($x): float => is_int($x) || is_float($x) ? (float) $x : 0.0, $r);
                $w1 = [$r[6], $r[7]];
                $v = [$r[8], $r[9]];
            }
            array_splice($vm->o, $depth);
        }

        return [$w1, $v];
    }

    /** @param list<array> $path @return array{float, float, float, float} */
    private static function bbox(array $path): array
    {
        $box = null;
        foreach ($path as $seg) {
            for ($k = 1; $k + 1 < count($seg); $k += 2) {
                $box = $box === null ? [$seg[$k], $seg[$k + 1], $seg[$k], $seg[$k + 1]]
                    : [min($box[0], $seg[$k]), min($box[1], $seg[$k + 1]), max($box[2], $seg[$k]), max($box[3], $seg[$k + 1])];
            }
        }

        return $box ?? [0.0, 0.0, 0.0, 0.0];
    }

    private static function glyphName(mixed $encoding, int $code): string
    {
        if ($encoding instanceof PsArray && $code >= 0 && $code < $encoding->len) {
            $n = $encoding->get($code);
            if ($n instanceof PsName) {
                return $n->name;
            }
        }

        return '.notdef';
    }

    /**
     * Runs a Type 3 glyph procedure (or a CIDFontType 1 BuildGlyph with the CID); painting inside it
     * reaches the device only when $paint is true.
     *
     * @return array{float, float} width in user space
     */
    private static function type3(Interpreter $vm, PsDict $font, array $fm, int $code, string|int $sel, array $cp, bool $paint): array
    {
        $buildGlyph = $font->vals['BuildGlyph'] ?? null;
        $buildChar = $font->vals['BuildChar'] ?? null;
        if ($buildGlyph === null && $buildChar === null) {
            throw new PsError('invalidfont', 'Type 3 font without BuildGlyph or BuildChar');
        }
        $saved = $vm->gs;
        $savedDevice = $vm->device;
        $vm->gs = $saved->copy();
        $ctm = $saved->ctm;
        $vm->gs->ctm = GraphicsOps::multiply($fm, [$ctm[0], $ctm[1], $ctm[2], $ctm[3], $cp[0], $cp[1]]);
        $vm->gs->path = [];
        $vm->gs->point = null;
        $vm->charWidth = null;
        if (!$paint) {
            $vm->device = new \Epskit\PostScript\NullDevice();
        }
        try {
            $vm->push($font);
            if ($buildGlyph !== null) {
                $vm->push(is_int($sel) ? $sel : PsName::lit($sel));
                $vm->callProc($buildGlyph);
            } else {
                $vm->push($code < 0 ? (is_int($sel) ? $sel : 0) : $code);
                $vm->callProc($buildChar);
            }
            $w = $vm->charWidth ?? [0.0, 0.0];
        } finally {
            $vm->gs = $saved;
            $vm->device = $savedDevice;
        }

        return GraphicsOps::dtransform($fm, $w[0], $w[1]);
    }
}
