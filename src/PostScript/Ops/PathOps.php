<?php

declare(strict_types=1);

namespace Epskit\PostScript\Ops;

use Epskit\PostScript\Interpreter;
use Epskit\PostScript\LoopFrame;
use Epskit\PostScript\PsError;
use Epskit\PostScript\PsName;

/**
 * Path construction and clipping operators (PLRM 4.4 and 8.1). Points are transformed by the CTM when
 * they are added, so the path is stored in device space.
 */
final class PathOps
{
    public static function install(Interpreter $vm): void
    {
        $vm->op('newpath', static function () use ($vm): void {
            self::newPath($vm);
        });
        $vm->op('currentpoint', static function () use ($vm): void {
            $p = $vm->gs->point ?? throw new PsError('nocurrentpoint');
            [$x, $y] = GraphicsOps::transform(GraphicsOps::invert($vm->gs->ctm), $p[0], $p[1]);
            $vm->push($x);
            $vm->push($y);
        });
        $vm->op('moveto', static function () use ($vm): void {
            $y = $vm->popFloat();
            $x = $vm->popFloat();
            self::moveTo($vm, ...GraphicsOps::transform($vm->gs->ctm, $x, $y));
        });
        $vm->op('rmoveto', static function () use ($vm): void {
            $dy = $vm->popFloat();
            $dx = $vm->popFloat();
            $p = $vm->gs->point ?? throw new PsError('nocurrentpoint');
            [$tx, $ty] = GraphicsOps::dtransform($vm->gs->ctm, $dx, $dy);
            self::moveTo($vm, $p[0] + $tx, $p[1] + $ty);
        });
        $vm->op('lineto', static function () use ($vm): void {
            $y = $vm->popFloat();
            $x = $vm->popFloat();
            self::lineTo($vm, ...GraphicsOps::transform($vm->gs->ctm, $x, $y));
        });
        $vm->op('rlineto', static function () use ($vm): void {
            $dy = $vm->popFloat();
            $dx = $vm->popFloat();
            $p = $vm->gs->point ?? throw new PsError('nocurrentpoint');
            [$tx, $ty] = GraphicsOps::dtransform($vm->gs->ctm, $dx, $dy);
            self::lineTo($vm, $p[0] + $tx, $p[1] + $ty);
        });
        $vm->op('curveto', static function () use ($vm): void {
            $v = self::popFloats($vm, 6);
            $m = $vm->gs->ctm;
            self::curveTo($vm, ...GraphicsOps::transform($m, $v[0], $v[1]), ...GraphicsOps::transform($m, $v[2], $v[3]), ...GraphicsOps::transform($m, $v[4], $v[5]));
        });
        $vm->op('rcurveto', static function () use ($vm): void {
            $v = self::popFloats($vm, 6);
            $p = $vm->gs->point ?? throw new PsError('nocurrentpoint');
            $m = $vm->gs->ctm;
            $pts = [];
            for ($i = 0; $i < 6; $i += 2) {
                [$dx, $dy] = GraphicsOps::dtransform($m, $v[$i], $v[$i + 1]);
                $pts[] = $p[0] + $dx;
                $pts[] = $p[1] + $dy;
            }
            self::curveTo($vm, ...$pts);
        });
        $vm->op('closepath', static function () use ($vm): void {
            $gs = $vm->gs;
            if ($gs->point !== null && $gs->path !== [] && end($gs->path)[0] !== 'h') {
                $gs->path[] = ['h'];
                $gs->point = $gs->subpathStart;
            }
        });
        $vm->op('arc', static function () use ($vm): void {
            [$x, $y, $r, $a1, $a2] = self::popFloats($vm, 5);
            while ($a2 < $a1) {
                $a2 += 360;
            }
            self::arc($vm, $x, $y, $r, $a1, $a2);
        });
        $vm->op('arcn', static function () use ($vm): void {
            [$x, $y, $r, $a1, $a2] = self::popFloats($vm, 5);
            while ($a2 > $a1) {
                $a2 -= 360;
            }
            self::arc($vm, $x, $y, $r, $a1, $a2);
        });
        $vm->op('arct', static function () use ($vm): void {
            [$x1, $y1, $x2, $y2, $r] = self::popFloats($vm, 5);
            self::arcTangent($vm, $x1, $y1, $x2, $y2, $r);
        });
        $vm->op('arcto', static function () use ($vm): void {
            [$x1, $y1, $x2, $y2, $r] = self::popFloats($vm, 5);
            foreach (self::arcTangent($vm, $x1, $y1, $x2, $y2, $r) as $v) {
                $vm->push($v);
            }
        });
        $vm->op('flattenpath', static function () use ($vm): void {
            $vm->gs->path = self::flatten($vm->gs->path, max(0.2, $vm->gs->flatness));
        });
        $vm->op('reversepath', static function () use ($vm): void {
            $vm->gs->path = self::reverse($vm->gs->path);
        });
        $vm->op('strokepath', static function () use ($vm): void {
            // Approximation until the PDF writer exists: keep the path itself.
            $vm->warnings['strokepath'] = 'strokepath approximated';
        });
        $vm->op('clippath', static function () use ($vm): void {
            $clip = $vm->gs->clip;
            if ($clip === []) {
                $size = DeviceOps::pageSize($vm);
                $vm->gs->path = [['m', 0.0, 0.0], ['l', $size[0], 0.0], ['l', $size[0], $size[1]], ['l', 0.0, $size[1]], ['h']];
            } else {
                $vm->gs->path = end($clip)[0];
            }
            $vm->gs->point = [0.0, 0.0];
            $vm->gs->subpathStart = [0.0, 0.0];
        });
        $vm->op('initclip', static function () use ($vm): void {
            $vm->gs->clip = [];
        });
        $vm->op('clip', static function () use ($vm): void {
            self::clip($vm, false);
        });
        $vm->op('eoclip', static function () use ($vm): void {
            self::clip($vm, true);
        });
        $vm->op('rectclip', static function () use ($vm): void {
            // rectclip clears the current path (PLRM)
            self::newPath($vm);
            self::appendRects($vm);
            self::clip($vm, false);
            self::newPath($vm);
        });
        $vm->op('pathbbox', static function () use ($vm): void {
            $inv = GraphicsOps::invert($vm->gs->ctm);
            $xs = [];
            $ys = [];
            foreach ($vm->gs->path as $seg) {
                for ($i = 1; $i + 1 < count($seg); $i += 2) {
                    [$x, $y] = GraphicsOps::transform($inv, $seg[$i], $seg[$i + 1]);
                    $xs[] = $x;
                    $ys[] = $y;
                }
            }
            if ($xs === []) {
                if ($vm->gs->point === null) {
                    throw new PsError('nocurrentpoint');
                }
                [$x, $y] = GraphicsOps::transform($inv, $vm->gs->point[0], $vm->gs->point[1]);
                $xs = [$x];
                $ys = [$y];
            }
            foreach ([min($xs), min($ys), max($xs), max($ys)] as $v) {
                $vm->push($v);
            }
        });
        $vm->op('pathforall', static function () use ($vm): void {
            $close = $vm->popProc();
            $curve = $vm->popProc();
            $line = $vm->popProc();
            $move = $vm->popProc();
            $inv = GraphicsOps::invert($vm->gs->ctm);
            $entries = [];
            foreach ($vm->gs->path as $seg) {
                $args = [];
                for ($i = 1; $i + 1 < count($seg); $i += 2) {
                    [$x, $y] = GraphicsOps::transform($inv, $seg[$i], $seg[$i + 1]);
                    $args[] = $x;
                    $args[] = $y;
                }
                $entries[] = [$args, ['m' => 0, 'l' => 1, 'c' => 2, 'h' => 3][$seg[0]]];
            }
            $vm->pushFrame(new LoopFrame(LoopFrame::FORALL_LIST, $move, $entries, [$move, $line, $curve, $close]));
        });
        // User paths (PLRM 4.6): only what procedure sets need.
        $vm->op('ucache', static function (): void {
        });
        $vm->op('setbbox', static function () use ($vm): void {
            self::popFloats($vm, 4);
        });
        $vm->op('upath', static function () use ($vm): void {
            $vm->popBool();
            $vm->push($vm->newProc([]));
        });
        $vm->op('uappend', static function () use ($vm): void {
            $vm->callProc($vm->popProc());
        });
        $vm->op('charpath', static function () use ($vm): void {
            $vm->popBool();
            $vm->popString();
            $vm->warnings['charpath'] = 'charpath not implemented yet';
        });
    }

    public static function newPath(Interpreter $vm): void
    {
        $vm->gs->path = [];
        $vm->gs->point = null;
        $vm->gs->subpathStart = null;
    }

    public static function moveTo(Interpreter $vm, float $x, float $y): void
    {
        $gs = $vm->gs;
        if ($gs->path !== [] && end($gs->path)[0] === 'm') {
            array_pop($gs->path); // consecutive movetos: keep the last
        }
        $gs->path[] = ['m', $x, $y];
        $gs->point = [$x, $y];
        $gs->subpathStart = [$x, $y];
    }

    public static function lineTo(Interpreter $vm, float $x, float $y): void
    {
        $gs = $vm->gs;
        if ($gs->point === null) {
            throw new PsError('nocurrentpoint');
        }
        if (end($gs->path)[0] === 'h') {
            $gs->path[] = ['m', $gs->point[0], $gs->point[1]];
        }
        $gs->path[] = ['l', $x, $y];
        $gs->point = [$x, $y];
    }

    public static function curveTo(Interpreter $vm, float $x1, float $y1, float $x2, float $y2, float $x3, float $y3): void
    {
        $gs = $vm->gs;
        if ($gs->point === null) {
            throw new PsError('nocurrentpoint');
        }
        if (end($gs->path)[0] === 'h') {
            $gs->path[] = ['m', $gs->point[0], $gs->point[1]];
        }
        $gs->path[] = ['c', $x1, $y1, $x2, $y2, $x3, $y3];
        $gs->point = [$x3, $y3];
    }

    /** @return list<float> */
    private static function popFloats(Interpreter $vm, int $n): array
    {
        $v = [];
        for ($i = 0; $i < $n; $i++) {
            array_unshift($v, $vm->popFloat());
        }

        return $v;
    }

    /** Appends an arc in user space (angles in degrees, counter-clockwise when a2 > a1) as Bézier curves. */
    public static function arc(Interpreter $vm, float $cx, float $cy, float $r, float $a1, float $a2): void
    {
        $m = $vm->gs->ctm;
        $start = [$cx + $r * cos(deg2rad($a1)), $cy + $r * sin(deg2rad($a1))];
        [$sx, $sy] = GraphicsOps::transform($m, $start[0], $start[1]);
        if ($vm->gs->point === null) {
            self::moveTo($vm, $sx, $sy);
        } else {
            self::lineTo($vm, $sx, $sy);
        }
        $sweep = $a2 - $a1;
        $n = max(1, (int) ceil(abs($sweep) / 90 - 1e-9));
        $step = deg2rad($sweep / $n);
        $k = 4 / 3 * tan($step / 4);
        $a = deg2rad($a1);
        for ($i = 0; $i < $n; $i++) {
            $b = $a + $step;
            $p1 = [$cx + $r * (cos($a) - $k * sin($a)), $cy + $r * (sin($a) + $k * cos($a))];
            $p2 = [$cx + $r * (cos($b) + $k * sin($b)), $cy + $r * (sin($b) - $k * cos($b))];
            $p3 = [$cx + $r * cos($b), $cy + $r * sin($b)];
            self::curveTo($vm, ...GraphicsOps::transform($m, ...$p1), ...GraphicsOps::transform($m, ...$p2), ...GraphicsOps::transform($m, ...$p3));
            $a = $b;
        }
    }

    /** arct / arcto: arc tangent to two lines; returns the tangent points in user space. @return list<float> */
    private static function arcTangent(Interpreter $vm, float $x1, float $y1, float $x2, float $y2, float $r): array
    {
        $p = $vm->gs->point ?? throw new PsError('nocurrentpoint');
        [$x0, $y0] = GraphicsOps::transform(GraphicsOps::invert($vm->gs->ctm), $p[0], $p[1]);
        $d0 = [$x0 - $x1, $y0 - $y1];
        $d2 = [$x2 - $x1, $y2 - $y1];
        $l0 = hypot(...$d0);
        $l2 = hypot(...$d2);
        if ($l0 == 0 || $l2 == 0) {
            throw new PsError('undefinedresult');
        }
        $cos = ($d0[0] * $d2[0] + $d0[1] * $d2[1]) / ($l0 * $l2);
        $theta = acos(max(-1.0, min(1.0, $cos)));
        if (abs(sin($theta)) < 1e-9) {
            self::lineTo($vm, ...GraphicsOps::transform($vm->gs->ctm, $x1, $y1));

            return [$x1, $y1, $x1, $y1];
        }
        $dist = $r / tan($theta / 2);
        $t1 = [$x1 + $d0[0] / $l0 * $dist, $y1 + $d0[1] / $l0 * $dist];
        $t2 = [$x1 + $d2[0] / $l2 * $dist, $y1 + $d2[1] / $l2 * $dist];
        $cross = $d0[0] * $d2[1] - $d0[1] * $d2[0];
        // centre: from the corner along the bisector
        $bis = [$d0[0] / $l0 + $d2[0] / $l2, $d0[1] / $l0 + $d2[1] / $l2];
        $bl = hypot(...$bis);
        $cdist = $r / sin($theta / 2);
        $c = [$x1 + $bis[0] / $bl * $cdist, $y1 + $bis[1] / $bl * $cdist];
        $a1 = rad2deg(atan2($t1[1] - $c[1], $t1[0] - $c[0]));
        $a2 = rad2deg(atan2($t2[1] - $c[1], $t2[0] - $c[0]));
        self::lineTo($vm, ...GraphicsOps::transform($vm->gs->ctm, $t1[0], $t1[1]));
        if ($cross > 0) { // clockwise
            while ($a2 > $a1) {
                $a2 -= 360;
            }
        } else {
            while ($a2 < $a1) {
                $a2 += 360;
            }
        }
        self::arc($vm, $c[0], $c[1], $r, $a1, $a2);

        return [$t1[0], $t1[1], $t2[0], $t2[1]];
    }

    private static function clip(Interpreter $vm, bool $evenOdd): void
    {
        $vm->gs->clip[] = [$vm->gs->path, $evenOdd];
    }

    /** Appends rectangles from rectfill/rectstroke/rectclip operands (x y w h, or a numeric array / string). */
    public static function appendRects(Interpreter $vm): void
    {
        $top = $vm->peek();
        if ($top instanceof \Epskit\PostScript\PsArray) {
            $vals = $vm->popArray()->items();
        } elseif ($top instanceof \Epskit\PostScript\PsString) {
            throw new PsError('typecheck', 'encoded number strings are not supported');
        } else {
            $vals = self::popFloats($vm, 4);
        }
        if (count($vals) % 4 !== 0) {
            throw new PsError('rangecheck');
        }
        $m = $vm->gs->ctm;
        for ($i = 0; $i < count($vals); $i += 4) {
            [$x, $y, $w, $h] = array_map('floatval', array_slice($vals, $i, 4));
            self::moveTo($vm, ...GraphicsOps::transform($m, $x, $y));
            self::lineTo($vm, ...GraphicsOps::transform($m, $x + $w, $y));
            self::lineTo($vm, ...GraphicsOps::transform($m, $x + $w, $y + $h));
            self::lineTo($vm, ...GraphicsOps::transform($m, $x, $y + $h));
            $vm->gs->path[] = ['h'];
            $vm->gs->point = $vm->gs->subpathStart;
        }
    }

    /** @param list<array> $path @return list<array> */
    public static function flatten(array $path, float $tolerance): array
    {
        $out = [];
        $cur = [0.0, 0.0];
        foreach ($path as $seg) {
            if ($seg[0] === 'c') {
                $len = hypot($seg[1] - $cur[0], $seg[2] - $cur[1]) + hypot($seg[3] - $seg[1], $seg[4] - $seg[2]) + hypot($seg[5] - $seg[3], $seg[6] - $seg[4]);
                $n = max(1, min(100, (int) ceil(sqrt($len / $tolerance))));
                for ($i = 1; $i <= $n; $i++) {
                    $t = $i / $n;
                    $u = 1 - $t;
                    $out[] = ['l',
                        $u * $u * $u * $cur[0] + 3 * $u * $u * $t * $seg[1] + 3 * $u * $t * $t * $seg[3] + $t * $t * $t * $seg[5],
                        $u * $u * $u * $cur[1] + 3 * $u * $u * $t * $seg[2] + 3 * $u * $t * $t * $seg[4] + $t * $t * $t * $seg[6]];
                }
                $cur = [$seg[5], $seg[6]];
            } else {
                $out[] = $seg;
                if ($seg[0] !== 'h') {
                    $cur = [$seg[1], $seg[2]];
                }
            }
        }

        return $out;
    }

    /** @param list<array> $path @return list<array> */
    private static function reverse(array $path): array
    {
        $subpaths = [];
        $current = [];
        foreach ($path as $seg) {
            if ($seg[0] === 'm' && $current !== []) {
                $subpaths[] = $current;
                $current = [];
            }
            $current[] = $seg;
        }
        if ($current !== []) {
            $subpaths[] = $current;
        }
        $out = [];
        foreach ($subpaths as $sp) {
            $closed = end($sp)[0] === 'h';
            $pts = [];
            $segs = [];
            foreach ($sp as $seg) {
                if ($seg[0] === 'm' || $seg[0] === 'l') {
                    $pts[] = [$seg[1], $seg[2]];
                    $segs[] = $seg[0];
                } elseif ($seg[0] === 'c') {
                    $pts[] = [$seg[5], $seg[6], $seg[1], $seg[2], $seg[3], $seg[4]];
                    $segs[] = 'c';
                }
            }
            $n = count($pts);
            if ($n === 0) {
                continue;
            }
            $last = $pts[$n - 1];
            $out[] = ['m', $last[0], $last[1]];
            for ($i = $n - 1; $i >= 1; $i--) {
                $prev = $pts[$i - 1];
                if ($segs[$i] === 'c') {
                    $out[] = ['c', $pts[$i][4], $pts[$i][5], $pts[$i][2], $pts[$i][3], $prev[0], $prev[1]];
                } else {
                    $out[] = ['l', $prev[0], $prev[1]];
                }
            }
            if ($closed) {
                $out[] = ['h'];
            }
        }

        return $out;
    }
}
