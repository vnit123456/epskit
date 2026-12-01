<?php

declare(strict_types=1);

namespace Epskit\PostScript\Ops;

use Epskit\PostScript\GraphicsState;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\PsArray;
use Epskit\PostScript\PsDict;
use Epskit\PostScript\PsError;
use Epskit\PostScript\PsGState;
use Epskit\PostScript\PsName;
use Epskit\PostScript\PsString;

/**
 * Graphics state, color, halftone/transfer and coordinate system operators (PLRM 8.1).
 * Device-dependent parameters (screens, transfer, black generation…) are stored and returned only.
 */
final class GraphicsOps
{
    /** Number of color components per color space family (Pattern: none, Indexed: one index). */
    private const COMPONENTS = [
        'DeviceGray' => 1, 'DeviceRGB' => 3, 'DeviceCMYK' => 4, 'CIEBasedA' => 1, 'CIEBasedABC' => 3,
        'CIEBasedDEF' => 3, 'CIEBasedDEFG' => 4, 'Indexed' => 1, 'Separation' => 1, 'Pattern' => 0,
        'DeviceN' => -1, 'ICCBased' => -1, 'CalGray' => 1, 'CalRGB' => 3, 'Lab' => 3, 'DevicePixel' => 1,
    ];

    public static function install(Interpreter $vm): void
    {
        // ---------------------------------------------------------------- graphics state stack
        $vm->op('gsave', static function () use ($vm): void {
            if (count($vm->gstack) > 5000) {
                throw new PsError('limitcheck');
            }
            $vm->gstack[] = $vm->gs;
            $vm->gs = $vm->gs->copy();
        });
        $vm->op('grestore', static function () use ($vm): void {
            $top = end($vm->gstack);
            if ($top === false) {
                return;
            }
            if ($top->fromSave) {
                $vm->gs = $top->copy(); // grestore does not pop a state pushed by save
            } else {
                $vm->gs = array_pop($vm->gstack);
            }
        });
        $vm->op('grestoreall', static function () use ($vm): void {
            while (($top = end($vm->gstack)) !== false && !$top->fromSave) {
                $vm->gs = array_pop($vm->gstack);
            }
            if ($top !== false) {
                $vm->gs = $top->copy();
            }
        });
        $vm->op('initgraphics', static function () use ($vm): void {
            self::initGraphics($vm);
        });
        $vm->op('gstate', static function () use ($vm): void {
            $vm->push(new PsGState($vm->gs->copy()));
        });
        $vm->op('currentgstate', static function () use ($vm): void {
            $g = $vm->pop();
            if (!$g instanceof PsGState) {
                throw new PsError('typecheck');
            }
            $g->gs = $vm->gs->copy();
            $vm->o[] = $g;
        });
        $vm->op('setgstate', static function () use ($vm): void {
            $g = $vm->pop();
            if (!$g instanceof PsGState) {
                throw new PsError('typecheck');
            }
            $vm->gs = $g->gs->copy();
        });
        $vm->op('clipsave', static function () use ($vm): void {
            $vm->gstack[] = $vm->gs;
            $vm->gs = $vm->gs->copy();
        });
        $vm->op('cliprestore', static function () use ($vm): void {
            $top = end($vm->gstack);
            if ($top !== false) {
                $vm->gs->clip = $top->clip;
                if (!$top->fromSave) {
                    array_pop($vm->gstack);
                }
            }
        });

        // ---------------------------------------------------------------- line and device parameters
        $vm->op('setlinewidth', static function () use ($vm): void {
            $vm->gs->lineWidth = abs($vm->popFloat());
        });
        $vm->op('currentlinewidth', static function () use ($vm): void {
            $vm->push($vm->gs->lineWidth);
        });
        $vm->op('setlinecap', static function () use ($vm): void {
            $v = $vm->popInt();
            if ($v < 0 || $v > 2) {
                throw new PsError('rangecheck');
            }
            $vm->gs->lineCap = $v;
        });
        $vm->op('currentlinecap', static function () use ($vm): void {
            $vm->push($vm->gs->lineCap);
        });
        $vm->op('setlinejoin', static function () use ($vm): void {
            $v = $vm->popInt();
            if ($v < 0 || $v > 2) {
                throw new PsError('rangecheck');
            }
            $vm->gs->lineJoin = $v;
        });
        $vm->op('currentlinejoin', static function () use ($vm): void {
            $vm->push($vm->gs->lineJoin);
        });
        $vm->op('setmiterlimit', static function () use ($vm): void {
            $v = $vm->popFloat();
            if ($v < 1) {
                throw new PsError('rangecheck');
            }
            $vm->gs->miterLimit = $v;
        });
        $vm->op('currentmiterlimit', static function () use ($vm): void {
            $vm->push($vm->gs->miterLimit);
        });
        $vm->op('setdash', static function () use ($vm): void {
            $offset = $vm->popFloat();
            $arr = $vm->popArray();
            $dash = [];
            $total = 0.0;
            foreach ($arr->items() as $v) {
                if (!is_int($v) && !is_float($v)) {
                    throw new PsError('typecheck');
                }
                if ($v < 0) {
                    throw new PsError('rangecheck');
                }
                $dash[] = (float) $v;
                $total += $v;
            }
            if ($dash !== [] && $total == 0) {
                throw new PsError('rangecheck');
            }
            $vm->gs->dash = $dash;
            $vm->gs->dashOffset = $offset;
        });
        $vm->op('currentdash', static function () use ($vm): void {
            $vm->push($vm->newArray($vm->gs->dash));
            $vm->push($vm->gs->dashOffset);
        });
        $vm->op('setflat', static function () use ($vm): void {
            $vm->gs->flatness = max(0.2, min(100.0, $vm->popFloat()));
        });
        $vm->op('currentflat', static function () use ($vm): void {
            $vm->push($vm->gs->flatness);
        });
        $vm->op('setstrokeadjust', static function () use ($vm): void {
            $vm->gs->strokeAdjust = $vm->popBool();
        });
        $vm->op('currentstrokeadjust', static function () use ($vm): void {
            $vm->push($vm->gs->strokeAdjust);
        });
        $vm->op('setoverprint', static function () use ($vm): void {
            $vm->gs->overprint = $vm->popBool();
        });
        $vm->op('currentoverprint', static function () use ($vm): void {
            $vm->push($vm->gs->overprint);
        });
        $vm->op('setsmoothness', static function () use ($vm): void {
            $vm->gs->smoothness = max(0.0, min(1.0, $vm->popFloat()));
        });
        $vm->op('currentsmoothness', static function () use ($vm): void {
            $vm->push($vm->gs->smoothness);
        });

        // ---------------------------------------------------------------- color
        $vm->op('setcolorspace', static function () use ($vm): void {
            self::setColorSpace($vm, $vm->pop());
        });
        $vm->op('currentcolorspace', static function () use ($vm): void {
            $cs = $vm->gs->colorSpace;
            $vm->push($cs instanceof PsArray ? $cs : $vm->newArray([$cs]));
        });
        $vm->op('setcolor', static function () use ($vm): void {
            self::setColor($vm);
        });
        $vm->op('currentcolor', static function () use ($vm): void {
            foreach ($vm->gs->color as $c) {
                $vm->push($c);
            }
            if ($vm->gs->family === 'Pattern' && $vm->gs->pattern !== null) {
                $vm->push($vm->gs->pattern);
            }
        });
        $vm->op('setgray', static function () use ($vm): void {
            $g = self::clamp($vm->popFloat());
            self::setDevice($vm, 'DeviceGray', [$g]);
        });
        $vm->op('setrgbcolor', static function () use ($vm): void {
            $b = self::clamp($vm->popFloat());
            $g = self::clamp($vm->popFloat());
            $r = self::clamp($vm->popFloat());
            self::setDevice($vm, 'DeviceRGB', [$r, $g, $b]);
        });
        $vm->op('setcmykcolor', static function () use ($vm): void {
            $k = self::clamp($vm->popFloat());
            $y = self::clamp($vm->popFloat());
            $m = self::clamp($vm->popFloat());
            $c = self::clamp($vm->popFloat());
            self::setDevice($vm, 'DeviceCMYK', [$c, $m, $y, $k]);
        });
        $vm->op('sethsbcolor', static function () use ($vm): void {
            $b = self::clamp($vm->popFloat());
            $s = self::clamp($vm->popFloat());
            $h = self::clamp($vm->popFloat());
            self::setDevice($vm, 'DeviceRGB', self::hsbToRgb($h, $s, $b));
        });
        $vm->op('currentgray', static function () use ($vm): void {
            $vm->push(self::toGray(self::colorAsRgbOrCmyk($vm)));
        });
        $vm->op('currentrgbcolor', static function () use ($vm): void {
            foreach (self::toRgb(self::colorAsRgbOrCmyk($vm)) as $v) {
                $vm->push($v);
            }
        });
        $vm->op('currenthsbcolor', static function () use ($vm): void {
            foreach (self::rgbToHsb(...self::toRgb(self::colorAsRgbOrCmyk($vm))) as $v) {
                $vm->push($v);
            }
        });
        $vm->op('currentcmykcolor', static function () use ($vm): void {
            foreach (self::toCmyk(self::colorAsRgbOrCmyk($vm)) as $v) {
                $vm->push($v);
            }
        });

        // ---------------------------------------------------------------- halftones and transfer (stored only)
        $vm->op('setscreen', static function () use ($vm): void {
            $proc = $vm->pop();
            $angle = $vm->popNum();
            $freq = $vm->popNum();
            $vm->gs->screen = [$freq, $angle, $proc];
            $vm->gs->halftone = null;
        });
        $vm->op('currentscreen', static function () use ($vm): void {
            [$f, $a, $p] = $vm->gs->screen ?? [60.0, 45.0, self::defaultSpot($vm)];
            $vm->push($f);
            $vm->push($a);
            $vm->push($p);
        });
        $vm->op('setcolorscreen', static function () use ($vm): void {
            $vals = [];
            for ($i = 0; $i < 12; $i++) {
                array_unshift($vals, $vm->pop());
            }
            $vm->gs->colorScreen = $vals;
            $vm->gs->screen = array_slice($vals, 9, 3);
        });
        $vm->op('currentcolorscreen', static function () use ($vm): void {
            $vals = $vm->gs->colorScreen ?? array_merge(...array_fill(0, 4, $vm->gs->screen ?? [60.0, 45.0, self::defaultSpot($vm)]));
            foreach ($vals as $v) {
                $vm->push($v);
            }
        });
        $vm->op('sethalftone', static function () use ($vm): void {
            $vm->gs->halftone = $vm->popDict();
        });
        $vm->op('currenthalftone', static function () use ($vm): void {
            if ($vm->gs->halftone instanceof PsDict) {
                $vm->push($vm->gs->halftone);

                return;
            }
            [$f, $a, $p] = $vm->gs->screen ?? [60.0, 45.0, self::defaultSpot($vm)];
            $d = $vm->newDict(4);
            $d->vals = ['HalftoneType' => 1, 'Frequency' => $f, 'Angle' => $a, 'SpotFunction' => $p];
            $vm->push($d);
        });
        $vm->op('settransfer', static function () use ($vm): void {
            $vm->gs->transfer = $vm->popProc();
            $vm->gs->colorTransfer = null;
        });
        $vm->op('currenttransfer', static function () use ($vm): void {
            $vm->push($vm->gs->transfer ?? $vm->newProc([]));
        });
        $vm->op('setcolortransfer', static function () use ($vm): void {
            $procs = [];
            for ($i = 0; $i < 4; $i++) {
                array_unshift($procs, $vm->popProc());
            }
            $vm->gs->colorTransfer = $procs;
            $vm->gs->transfer = $procs[3];
        });
        $vm->op('currentcolortransfer', static function () use ($vm): void {
            $procs = $vm->gs->colorTransfer ?? array_fill(0, 4, $vm->gs->transfer ?? $vm->newProc([]));
            foreach ($procs as $p) {
                $vm->push($p);
            }
        });
        foreach (['blackGeneration' => 'blackgeneration', 'undercolorRemoval' => 'undercolorremoval'] as $prop => $name) {
            $vm->op('set' . $name, static function () use ($vm, $prop): void {
                $vm->gs->$prop = $vm->popProc();
            });
            $vm->op('current' . $name, static function () use ($vm, $prop): void {
                $vm->push($vm->gs->$prop ?? $vm->newProc([]));
            });
        }
        $vm->op('setcolorrendering', static function () use ($vm): void {
            $vm->gs->colorRendering = $vm->popDict();
        });
        $vm->op('currentcolorrendering', static function () use ($vm): void {
            $vm->push($vm->gs->colorRendering ?? ($vm->resources['ColorRendering']->vals['DefaultColorRendering'] ?? $vm->newDict()));
        });
        $vm->op('findcolorrendering', static function () use ($vm): void {
            $intent = $vm->popNameText();
            $crds = $vm->resources['ColorRendering'] ?? null;
            if ($crds !== null && isset($crds->vals[$intent])) {
                $vm->push(PsName::lit($intent));
                $vm->push(true);
            } else {
                $vm->push(PsName::lit('DefaultColorRendering'));
                $vm->push(false);
            }
        });

        // ---------------------------------------------------------------- coordinate systems
        $vm->op('matrix', static function () use ($vm): void {
            $vm->push($vm->newArray([1.0, 0.0, 0.0, 1.0, 0.0, 0.0]));
        });
        $vm->op('initmatrix', static function () use ($vm): void {
            $vm->gs->ctm = self::defaultMatrix($vm);
        });
        $vm->op('identmatrix', static function () use ($vm): void {
            $vm->push(self::fillMatrix($vm, $vm->popArray(), [1.0, 0.0, 0.0, 1.0, 0.0, 0.0]));
        });
        $vm->op('defaultmatrix', static function () use ($vm): void {
            $vm->push(self::fillMatrix($vm, $vm->popArray(), self::defaultMatrix($vm)));
        });
        $vm->op('currentmatrix', static function () use ($vm): void {
            $vm->push(self::fillMatrix($vm, $vm->popArray(), $vm->gs->ctm));
        });
        $vm->op('setmatrix', static function () use ($vm): void {
            $vm->gs->ctm = $vm->popMatrix();
        });
        $vm->op('translate', static function () use ($vm): void {
            $m = self::optionalMatrix($vm);
            $ty = $vm->popFloat();
            $tx = $vm->popFloat();
            self::applyOrStore($vm, $m, [1.0, 0.0, 0.0, 1.0, $tx, $ty]);
        });
        $vm->op('scale', static function () use ($vm): void {
            $m = self::optionalMatrix($vm);
            $sy = $vm->popFloat();
            $sx = $vm->popFloat();
            self::applyOrStore($vm, $m, [$sx, 0.0, 0.0, $sy, 0.0, 0.0]);
        });
        $vm->op('rotate', static function () use ($vm): void {
            $m = self::optionalMatrix($vm);
            $a = deg2rad($vm->popFloat());
            $c = cos($a);
            $s = sin($a);
            self::applyOrStore($vm, $m, [$c, $s, -$s, $c, 0.0, 0.0]);
        });
        $vm->op('concat', static function () use ($vm): void {
            $vm->gs->ctm = self::multiply($vm->popMatrix(), $vm->gs->ctm);
        });
        $vm->op('concatmatrix', static function () use ($vm): void {
            $dst = $vm->popArray();
            $m2 = $vm->popMatrix();
            $m1 = $vm->popMatrix();
            $vm->push(self::fillMatrix($vm, $dst, self::multiply($m1, $m2)));
        });
        $vm->op('invertmatrix', static function () use ($vm): void {
            $dst = $vm->popArray();
            $vm->push(self::fillMatrix($vm, $dst, self::invert($vm->popMatrix())));
        });
        foreach (['transform' => [false, false], 'dtransform' => [false, true], 'itransform' => [true, false], 'idtransform' => [true, true]] as $name => [$inverse, $delta]) {
            $vm->op($name, static function () use ($vm, $inverse, $delta): void {
                $m = $vm->peek() instanceof PsArray ? $vm->popMatrix() : $vm->gs->ctm;
                $y = $vm->popFloat();
                $x = $vm->popFloat();
                if ($inverse) {
                    $m = self::invert($m);
                }
                [$tx, $ty] = $delta ? self::dtransform($m, $x, $y) : self::transform($m, $x, $y);
                $vm->o[] = $tx;
                $vm->o[] = $ty;
            });
        }
    }

    // ---------------------------------------------------------------- helpers used by other operator groups

    public static function initGraphics(Interpreter $vm): void
    {
        $gs = $vm->gs;
        $gs->ctm = self::defaultMatrix($vm);
        $gs->path = [];
        $gs->point = null;
        $gs->subpathStart = null;
        $gs->clip = [];
        $gs->colorSpace = PsName::lit('DeviceGray');
        $gs->family = 'DeviceGray';
        $gs->color = [0.0];
        $gs->pattern = null;
        $gs->lineWidth = 1.0;
        $gs->lineCap = 0;
        $gs->lineJoin = 0;
        $gs->miterLimit = 10.0;
        $gs->dash = [];
        $gs->dashOffset = 0.0;
        $gs->strokeAdjust = false;
    }

    /** @return array{float, float, float, float, float, float} device space is PostScript points */
    public static function defaultMatrix(Interpreter $vm): array
    {
        return [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
    }

    /** a × b (apply a, then b). @return array{float, float, float, float, float, float} */
    public static function multiply(array $a, array $b): array
    {
        return [
            $a[0] * $b[0] + $a[1] * $b[2],
            $a[0] * $b[1] + $a[1] * $b[3],
            $a[2] * $b[0] + $a[3] * $b[2],
            $a[2] * $b[1] + $a[3] * $b[3],
            $a[4] * $b[0] + $a[5] * $b[2] + $b[4],
            $a[4] * $b[1] + $a[5] * $b[3] + $b[5],
        ];
    }

    /** @return array{float, float, float, float, float, float} */
    public static function invert(array $m): array
    {
        $det = $m[0] * $m[3] - $m[1] * $m[2];
        if (abs($det) < 1e-12) {
            throw new PsError('undefinedresult');
        }

        return [
            $m[3] / $det, -$m[1] / $det, -$m[2] / $det, $m[0] / $det,
            ($m[2] * $m[5] - $m[3] * $m[4]) / $det, ($m[1] * $m[4] - $m[0] * $m[5]) / $det,
        ];
    }

    /** @return array{float, float} */
    public static function transform(array $m, float $x, float $y): array
    {
        return [$m[0] * $x + $m[2] * $y + $m[4], $m[1] * $x + $m[3] * $y + $m[5]];
    }

    /** @return array{float, float} */
    public static function dtransform(array $m, float $x, float $y): array
    {
        return [$m[0] * $x + $m[2] * $y, $m[1] * $x + $m[3] * $y];
    }

    private static function optionalMatrix(Interpreter $vm): ?PsArray
    {
        return $vm->peek() instanceof PsArray ? $vm->popArray() : null;
    }

    private static function applyOrStore(Interpreter $vm, ?PsArray $m, array $t): void
    {
        if ($m === null) {
            $vm->gs->ctm = self::multiply($t, $vm->gs->ctm);
        } else {
            $vm->push(self::fillMatrix($vm, $m, $t));
        }
    }

    private static function fillMatrix(Interpreter $vm, PsArray $a, array $m): PsArray
    {
        if ($a->len !== 6) {
            throw new PsError('rangecheck');
        }
        $vm->arrayPutInterval($a, 0, array_map('floatval', $m));

        return $a;
    }

    private static function defaultSpot(Interpreter $vm): PsArray
    {
        static $cache = null;
        if ($cache === null || $cache[0] !== $vm) {
            $proc = $vm->newProc([180, PsName::exe('mul'), PsName::exe('cos'), PsName::exe('exch'), 180, PsName::exe('mul'),
                PsName::exe('cos'), PsName::exe('add'), 2, PsName::exe('div')]);
            $cache = [$vm, $proc];
        }

        return $cache[1];
    }

    public static function clamp(float $v): float
    {
        return max(0.0, min(1.0, $v));
    }

    /** @param list<float> $color */
    private static function setDevice(Interpreter $vm, string $family, array $color): void
    {
        $vm->gs->colorSpace = PsName::lit($family);
        $vm->gs->family = $family;
        $vm->gs->color = $color;
        $vm->gs->pattern = null;
    }

    public static function familyOf(mixed $cs): string
    {
        if ($cs instanceof PsName) {
            return $cs->name;
        }
        if ($cs instanceof PsArray && $cs->len > 0) {
            $f = $cs->get(0);
            if ($f instanceof PsName) {
                return $f->name;
            }
        }
        throw new PsError('typecheck');
    }

    public static function componentCount(mixed $cs): int
    {
        $family = self::familyOf($cs);
        $n = self::COMPONENTS[$family] ?? throw new PsError('undefined', 'color space ' . $family);
        if ($family === 'DeviceN') {
            $names = $cs instanceof PsArray && $cs->len > 1 ? $cs->get(1) : null;

            return $names instanceof PsArray ? $names->len : throw new PsError('rangecheck');
        }
        if ($family === 'ICCBased') {
            $stream = $cs instanceof PsArray && $cs->len > 1 ? $cs->get(1) : null;

            return $stream instanceof PsDict && is_int($stream->vals['N'] ?? null) ? $stream->vals['N'] : 3;
        }

        return $n;
    }

    public static function setColorSpace(Interpreter $vm, mixed $cs): void
    {
        $family = self::familyOf($cs);
        if (!isset(self::COMPONENTS[$family])) {
            throw new PsError('undefined', 'color space ' . $family);
        }
        if ($cs instanceof PsName && in_array($family, ['Indexed', 'Separation', 'DeviceN', 'CIEBasedA', 'CIEBasedABC', 'CIEBasedDEF', 'CIEBasedDEFG'], true)) {
            throw new PsError('typecheck'); // these families need parameters
        }
        if ($cs instanceof PsArray) {
            $min = ['Indexed' => 4, 'Separation' => 4, 'DeviceN' => 4, 'CIEBasedA' => 2, 'CIEBasedABC' => 2, 'CIEBasedDEF' => 2, 'CIEBasedDEFG' => 2][$family] ?? 1;
            if ($cs->len < $min) {
                throw new PsError('rangecheck');
            }
        }
        $n = self::componentCount($cs);
        $vm->gs->colorSpace = $cs;
        $vm->gs->family = $family;
        $vm->gs->pattern = null;
        $vm->gs->color = match ($family) {
            'DeviceCMYK' => [0.0, 0.0, 0.0, 1.0],
            'Separation', 'DeviceN' => array_fill(0, $n, 1.0),
            'Pattern' => [],
            default => array_fill(0, $n, 0.0),
        };
    }

    private static function setColor(Interpreter $vm): void
    {
        $gs = $vm->gs;
        if ($gs->family === 'Pattern') {
            $pattern = $vm->pop();
            if (!$pattern instanceof PsDict) {
                throw new PsError('typecheck');
            }
            $base = $gs->colorSpace instanceof PsArray && $gs->colorSpace->len > 1 ? $gs->colorSpace->get(1) : null;
            $comps = [];
            if ($base !== null && ($pattern->vals['PaintType'] ?? 1) === 2) {
                for ($i = self::componentCount($base); $i > 0; $i--) {
                    array_unshift($comps, $vm->popFloat());
                }
            }
            $gs->pattern = $pattern;
            $gs->color = $comps;

            return;
        }
        $n = count($gs->color);
        $comps = [];
        for ($i = 0; $i < $n; $i++) {
            array_unshift($comps, $vm->popFloat());
        }
        if ($gs->family === 'Indexed') {
            $hival = $gs->colorSpace->get(2);
            $comps[0] = (float) max(0, min(is_int($hival) ? $hival : 255, (int) round($comps[0])));
        } elseif (in_array($gs->family, ['DeviceGray', 'DeviceRGB', 'DeviceCMYK', 'Separation', 'DeviceN'], true)) {
            $comps = array_map([self::class, 'clamp'], $comps);
        }
        $gs->color = $comps;
    }

    /**
     * The current color converted to DeviceRGB or DeviceCMYK values, following Indexed lookups and
     * Separation / DeviceN tint transforms (run as PostScript procedures).
     *
     * @return array{string, list<float>}
     */
    public static function colorAsRgbOrCmyk(Interpreter $vm, ?GraphicsState $gs = null): array
    {
        $gs ??= $vm->gs;

        return self::convert($vm, $gs->colorSpace, $gs->color, 0);
    }

    /**
     * @param list<float> $color
     * @return array{string, list<float>} 'gray' | 'rgb' | 'cmyk' and values
     */
    public static function convert(Interpreter $vm, mixed $cs, array $color, int $depth): array
    {
        if ($depth > 8) {
            throw new PsError('limitcheck');
        }
        $family = self::familyOf($cs);
        switch ($family) {
            case 'DeviceGray':
            case 'CIEBasedA':
            case 'CalGray':
                return ['gray', [(float) ($color[0] ?? 0)]];
            case 'DeviceRGB':
            case 'CIEBasedABC':
            case 'CIEBasedDEF':
            case 'CalRGB':
                return ['rgb', array_map('floatval', array_pad($color, 3, 0.0))];
            case 'DeviceCMYK':
            case 'CIEBasedDEFG':
                return ['cmyk', array_map('floatval', array_pad($color, 4, 0.0))];
            case 'Indexed':
                $base = $cs->get(1);
                $hival = $cs->get(2);
                $lookup = $cs->get(3);
                $n = self::componentCount($base);
                $index = (int) ($color[0] ?? 0);
                if ($lookup instanceof PsString) {
                    $vals = [];
                    for ($k = 0; $k < $n; $k++) {
                        $p = $index * $n + $k;
                        $vals[] = $p < $lookup->len ? $lookup->byteAt($p) / 255 : 0.0;
                    }
                } else {
                    $vm->push($index);
                    $vals = self::callTint($vm, $lookup, $n);
                }

                return self::convert($vm, $base, $vals, $depth + 1);
            case 'Separation':
            case 'DeviceN':
                $alt = $cs->get(2);
                $tint = $cs->get(3);
                foreach ($color as $c) {
                    $vm->push($c);
                }

                return self::convert($vm, $alt, self::callTint($vm, $tint, self::componentCount($alt)), $depth + 1);
            default:
                return ['gray', [0.0]];
        }
    }

    /** Runs a tint transform (or Indexed lookup procedure) and pops its $n results. @return list<float> */
    private static function callTint(Interpreter $vm, mixed $proc, int $n): array
    {
        $vm->callProc($proc);
        $vals = [];
        for ($i = 0; $i < $n; $i++) {
            array_unshift($vals, (float) $vm->popNum());
        }

        return $vals;
    }

    /** @param array{string, list<float>} $c */
    public static function toGray(array $c): float
    {
        [$space, $v] = $c;

        return match ($space) {
            'gray' => $v[0],
            'rgb' => self::clamp(0.3 * $v[0] + 0.59 * $v[1] + 0.11 * $v[2]),
            default => 1.0 - min(1.0, 0.3 * $v[0] + 0.59 * $v[1] + 0.11 * $v[2] + $v[3]),
        };
    }

    /** @param array{string, list<float>} $c @return list<float> */
    public static function toRgb(array $c): array
    {
        [$space, $v] = $c;

        return match ($space) {
            'gray' => [$v[0], $v[0], $v[0]],
            'rgb' => [$v[0], $v[1], $v[2]],
            default => [1.0 - min(1.0, $v[0] + $v[3]), 1.0 - min(1.0, $v[1] + $v[3]), 1.0 - min(1.0, $v[2] + $v[3])],
        };
    }

    /** @param array{string, list<float>} $c @return list<float> */
    public static function toCmyk(array $c): array
    {
        [$space, $v] = $c;
        if ($space === 'cmyk') {
            return [$v[0], $v[1], $v[2], $v[3]];
        }
        if ($space === 'gray') {
            return [0.0, 0.0, 0.0, 1.0 - $v[0]];
        }
        $cc = 1.0 - $v[0];
        $m = 1.0 - $v[1];
        $y = 1.0 - $v[2];
        $k = min($cc, $m, $y);

        return [$cc - $k, $m - $k, $y - $k, $k];
    }

    /** @return list<float> */
    public static function hsbToRgb(float $h, float $s, float $b): array
    {
        if ($s == 0) {
            return [$b, $b, $b];
        }
        $h6 = ($h >= 1.0 ? 0.0 : $h) * 6;
        $i = (int) floor($h6);
        $f = $h6 - $i;
        $p = $b * (1 - $s);
        $q = $b * (1 - $s * $f);
        $t = $b * (1 - $s * (1 - $f));

        return match ($i) {
            0 => [$b, $t, $p],
            1 => [$q, $b, $p],
            2 => [$p, $b, $t],
            3 => [$p, $q, $b],
            4 => [$t, $p, $b],
            default => [$b, $p, $q],
        };
    }

    /** @return list<float> */
    public static function rgbToHsb(float $r, float $g, float $b): array
    {
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $d = $max - $min;
        $s = $max == 0 ? 0.0 : $d / $max;
        if ($d == 0) {
            return [0.0, $s, $max];
        }
        $h = match (true) {
            $max == $r => ($g - $b) / $d + ($g < $b ? 6 : 0),
            $max == $g => ($b - $r) / $d + 2,
            default => ($r - $g) / $d + 4,
        };

        return [$h / 6, $s, $max];
    }
}
