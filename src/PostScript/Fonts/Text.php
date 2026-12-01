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
 * Text painting (PLRM 5.1–5.7): maps character codes to glyphs through the font's Encoding, gets each
 * glyph's outline and width, and paints the outlines as filled paths (so the PDF needs no fonts).
 *
 *  - Type 1 fonts: outlines from the charstrings (Type1Glyphs);
 *  - Type 3 fonts: BuildGlyph / BuildChar run with the glyph space mapped to the current point;
 *  - other font types are measured with placeholder metrics and reported as not rendered.
 */
final class Text
{
    public const PAINT = 'paint';
    public const PATH = 'path';
    public const MEASURE = 'measure';

    /**
     * Shows (or measures, or adds to the path) a string with the current font.
     *
     * @param array{xshow?: list<array{float, float}>, ax?: float, ay?: float, cx?: float, cy?: float, char?: int, glyphs?: list<string>} $opt
     *        xshow: per-character user-space displacements replacing the widths; ax/ay: added to every
     *        width; cx/cy: added after each occurrence of char; glyphs: glyph names instead of codes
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
        $type = $font->vals['FontType'] ?? 1;
        $fm = self::fontMatrix($vm, $font);
        $ctm = $gs->ctm;
        $encoding = $font->vals['Encoding'] ?? null;
        $names = $opt['glyphs'] ?? null;
        $count = $names !== null ? count($names) : strlen($bytes);
        $outline = [];
        $total = [0.0, 0.0];

        for ($i = 0; $i < $count; $i++) {
            $code = $names !== null ? -1 : ord($bytes[$i]);
            $name = $names[$i] ?? self::glyphName($encoding, $code);
            $width = [0.0, 0.0];
            if ($type === 1) {
                $g = Type1Glyphs::glyph($vm, $font, $name) ?? Type1Glyphs::glyph($vm, $font, '.notdef');
                if ($g !== null) {
                    $width = GraphicsOps::dtransform($fm, $g['width'][0], $g['width'][1]);
                    if ($mode !== self::MEASURE && $g['path'] !== []) {
                        $m = GraphicsOps::multiply($fm, [$ctm[0], $ctm[1], $ctm[2], $ctm[3], 0.0, 0.0]);
                        $m[4] += $cp[0];
                        $m[5] += $cp[1];
                        foreach ($g['path'] as $seg) {
                            for ($k = 1; $k + 1 < count($seg); $k += 2) {
                                [$seg[$k], $seg[$k + 1]] = GraphicsOps::transform($m, $seg[$k], $seg[$k + 1]);
                            }
                            $outline[] = $seg;
                        }
                    }
                }
            } elseif ($type === 3) {
                $width = self::type3($vm, $font, $fm, $code, $name, $cp, $mode === self::PAINT);
            } else {
                $width = GraphicsOps::dtransform($fm, 500.0, 0.0); // placeholder metrics
                if ($mode !== self::MEASURE) {
                    $vm->warnings['fonttype' . $type] = 'text in FontType ' . $type . ' fonts is not drawn yet';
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

    /** Width of one character in user space, for cshow. @return array{float, float} */
    public static function charWidth(Interpreter $vm, int $code): array
    {
        return self::show($vm, chr($code), self::MEASURE);
    }

    /** @return array{float, float, float, float, float, float} */
    public static function fontMatrix(Interpreter $vm, PsDict $font): array
    {
        $fm = $font->vals['FontMatrix'] ?? null;

        return $fm instanceof PsArray && $fm->len === 6 ? $vm->matrixValues($fm) : [0.001, 0.0, 0.0, 0.001, 0.0, 0.0];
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
     * Runs a Type 3 glyph procedure; painting inside it reaches the device only when $paint is true.
     *
     * @return array{float, float} width in user space
     */
    private static function type3(Interpreter $vm, PsDict $font, array $fm, int $code, string $name, array $cp, bool $paint): array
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
                $vm->push(PsName::lit($name));
                $vm->callProc($buildGlyph);
            } else {
                $vm->push($code < 0 ? 0 : $code);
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
