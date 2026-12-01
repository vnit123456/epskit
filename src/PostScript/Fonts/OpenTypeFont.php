<?php

declare(strict_types=1);

namespace Epskit\PostScript\Fonts;

use Epskit\PostScript\PsError;

/**
 * Minimal reader for OpenType fonts (OpenType 1.9 spec; Adobe TN 5176 "The Compact Font Format
 * Specification" and TN 5177 "The Type 2 Charstring Format"): the cmap (Unicode → glyph), hmtx (advance
 * widths) and the outlines, either CFF charstrings (name-keyed or CID-keyed) or TrueType glyf contours
 * (quadratic curves converted to cubic, composite glyphs resolved). Font collections (.ttc) are read by
 * index. Used to draw substitute glyphs for fonts that an EPS file needs but does not embed. Fonts are
 * local files chosen by the application, but every offset is still checked.
 */
final class OpenTypeFont
{
    /** @var array<string, self> */
    private static array $loaded = [];

    public readonly int $unitsPerEm;
    public readonly int $glyphCount;

    private string $data;
    /** @var array<string, array{int, int}> tag => [offset, length] */
    private array $tables = [];
    private bool $trueType = false;
    private int $glyf = 0;
    private int $loca = 0;
    private bool $longLoca = false;
    /** Components left for the composite glyph being read (nested composites cannot multiply without end). */
    private int $componentBudget = 0;
    private int $cff;
    private CffIndex $charStrings;
    private ?CffIndex $globalSubrs;
    /** @var list<array{?CffIndex, float, float}> per FD (or one for name-keyed fonts): local subrs, defaultWidthX, nominalWidthX */
    private array $privates = [];
    /** FDSelect: format and offset, or null for name-keyed fonts */
    private ?array $fdSelect = null;
    /** @var list<array{int, int, int}>|null cmap groups: [first code, last code, first glyph], sorted */
    private ?array $cmapGroups = null;
    private int $hmtx = 0;
    private int $hMetrics = 0;
    /** @var array<int, list<array>> */
    private array $outlines = [];

    /** Loads a font file (font $index of a collection) once per process. */
    public static function load(string $path, int $index = 0): self
    {
        $key = $path . '#' . $index;
        if (isset(self::$loaded[$key])) {
            return self::$loaded[$key];
        }
        $data = @file_get_contents($path);
        if ($data === false) {
            throw new \RuntimeException('cannot read font ' . $path);
        }

        return self::$loaded[$key] = new self($data, $index);
    }

    public function __construct(string $data, int $index = 0)
    {
        $this->data = $data;
        $dir = 0;
        if (strlen($data) >= 16 && substr($data, 0, 4) === 'ttcf') {
            if ($index < 0 || $index >= $this->u32(8)) {
                throw new \RuntimeException('no font ' . $index . ' in the collection');
            }
            $dir = $this->u32(12 + 4 * $index);
        }
        $version = substr($data, $dir, 4);
        if (strlen($data) < $dir + 12 || !in_array($version, ['OTTO', "\0\1\0\0", 'true'], true)) {
            throw new \RuntimeException('not an OpenType or TrueType font');
        }
        $n = $this->u16($dir + 4);
        for ($i = 0; $i < $n; $i++) {
            $rec = $dir + 12 + 16 * $i;
            $tag = substr($data, $rec, 4);
            $off = $this->u32($rec + 8);
            $len = $this->u32($rec + 12);
            if ($off + $len <= strlen($data)) {
                $this->tables[$tag] = [$off, $len];
            }
        }
        $this->trueType = !isset($this->tables['CFF ']) && isset($this->tables['glyf'], $this->tables['loca']);
        foreach (['head', 'hhea', 'hmtx', 'maxp', 'cmap', $this->trueType ? 'glyf' : 'CFF '] as $t) {
            if (!isset($this->tables[$t])) {
                throw new \RuntimeException('font has no ' . trim($t) . ' table');
            }
        }
        $this->unitsPerEm = max(16, $this->u16($this->tables['head'][0] + 18));
        $this->glyphCount = $this->u16($this->tables['maxp'][0] + 4);
        $this->hMetrics = max(1, $this->u16($this->tables['hhea'][0] + 34));
        $this->hmtx = $this->tables['hmtx'][0];
        if ($this->trueType) {
            $this->glyf = $this->tables['glyf'][0];
            $this->loca = $this->tables['loca'][0];
            $this->longLoca = $this->u16($this->tables['head'][0] + 50) === 1;
        } else {
            $this->parseCff();
        }
    }

    /** Glyph for a Unicode code point (0 when the font has none). */
    public function glyphForUnicode(int $u): int
    {
        $this->cmapGroups ??= $this->parseCmap();
        $g = $this->cmapGroups;
        $lo = 0;
        $hi = count($g) - 1;
        while ($lo <= $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($u < $g[$mid][0]) {
                $hi = $mid - 1;
            } elseif ($u > $g[$mid][1]) {
                $lo = $mid + 1;
            } else {
                $gid = $g[$mid][2] + $u - $g[$mid][0];

                return $gid < $this->glyphCount ? $gid : 0;
            }
        }

        return 0;
    }

    /** Advance width in font units. */
    public function advance(int $gid): int
    {
        $i = min($gid, $this->hMetrics - 1);

        return $this->u16($this->hmtx + 4 * $i);
    }

    /** Outline in font units (y up): list of ['m', x, y], ['l', x, y], ['c', x1, y1, x2, y2, x3, y3], ['h']. */
    public function outline(int $gid): array
    {
        if (isset($this->outlines[$gid])) {
            return $this->outlines[$gid];
        }
        if (count($this->outlines) > 4000) {
            $this->outlines = [];
        }
        if ($this->trueType) {
            $this->componentBudget = 500;

            return $this->outlines[$gid] = $this->trueTypeOutline($gid, 0);
        }
        if ($gid < 0 || $gid >= $this->charStrings->count) {
            return [];
        }
        [$subrs, , ] = $this->privates[$this->fdFor($gid)] ?? $this->privates[0];
        $s = new Type2State();
        $this->run($this->charStrings->get($gid), $s, $subrs, 0);
        if ($s->path !== [] && end($s->path)[0] !== 'h') {
            $s->path[] = ['h'];
        }

        return $this->outlines[$gid] = $s->path;
    }

    // ------------------------------------------------------------------ TrueType

    /** @return list<array> */
    private function trueTypeOutline(int $gid, int $depth): array
    {
        if ($gid < 0 || $gid >= $this->glyphCount || $depth > 8) {
            return [];
        }
        [$start, $end] = $this->longLoca
            ? [$this->u32($this->loca + 4 * $gid), $this->u32($this->loca + 4 * $gid + 4)]
            : [2 * $this->u16($this->loca + 2 * $gid), 2 * $this->u16($this->loca + 2 * $gid + 2)];
        if ($end <= $start || $start + 10 > $this->tables['glyf'][1]) {
            return []; // empty glyph (space)
        }
        $at = $this->glyf + $start;
        $contours = $this->i16($at);
        if ($contours < 0) {
            return $this->compositeGlyph($at + 10, $depth);
        }
        $p = $at + 10;
        $ends = [];
        for ($i = 0; $i < $contours; $i++) {
            $ends[] = $this->u16($p);
            $p += 2;
        }
        $count = $ends === [] ? 0 : end($ends) + 1;
        if ($count > 20000) {
            return [];
        }
        $p += 2 + $this->u16($p); // instructions
        $flags = [];
        while (count($flags) < $count) {
            $f = ord($this->data[$p++] ?? "\0");
            $flags[] = $f;
            if ($f & 8) {
                $repeat = ord($this->data[$p++] ?? "\0");
                for ($r = 0; $r < $repeat && count($flags) < $count; $r++) {
                    $flags[] = $f;
                }
            }
        }
        $xs = [];
        $v = 0;
        foreach ($flags as $f) {
            if ($f & 2) {
                $d = ord($this->data[$p++] ?? "\0");
                $v += ($f & 16) ? $d : -$d;
            } elseif (!($f & 16)) {
                $v += $this->i16($p);
                $p += 2;
            }
            $xs[] = $v;
        }
        $ys = [];
        $v = 0;
        foreach ($flags as $f) {
            if ($f & 4) {
                $d = ord($this->data[$p++] ?? "\0");
                $v += ($f & 32) ? $d : -$d;
            } elseif (!($f & 32)) {
                $v += $this->i16($p);
                $p += 2;
            }
            $ys[] = $v;
        }
        $path = [];
        $first = 0;
        foreach ($ends as $last) {
            if ($last < $first || $last >= $count) {
                break;
            }
            $pts = [];
            for ($k = $first; $k <= $last; $k++) {
                $pts[] = [(float) $xs[$k], (float) $ys[$k], ($flags[$k] & 1) === 1];
            }
            array_push($path, ...self::quadraticContour($pts));
            $first = $last + 1;
        }

        return $path;
    }

    /**
     * One closed contour of on-curve and off-curve points as a path; consecutive off-curve points have
     * an implied on-curve point halfway, and each quadratic segment becomes a cubic one.
     *
     * @param list<array{float, float, bool}> $pts
     * @return list<array>
     */
    private static function quadraticContour(array $pts): array
    {
        $n = count($pts);
        if ($n < 2) {
            return [];
        }
        // start at an on-curve point (or halfway between two off-curve points)
        $startIndex = null;
        foreach ($pts as $i => $pt) {
            if ($pt[2]) {
                $startIndex = $i;
                break;
            }
        }
        if ($startIndex === null) {
            $start = [($pts[0][0] + $pts[$n - 1][0]) / 2, ($pts[0][1] + $pts[$n - 1][1]) / 2];
            $startIndex = 0;
            $order = $pts;
        } else {
            $start = [$pts[$startIndex][0], $pts[$startIndex][1]];
            $order = array_merge(array_slice($pts, $startIndex + 1), array_slice($pts, 0, $startIndex));
        }
        $order[] = [$start[0], $start[1], true];
        $path = [['m', $start[0], $start[1]]];
        $cur = $start;
        $ctrl = null;
        foreach ($order as [$x, $y, $on]) {
            if ($on) {
                if ($ctrl === null) {
                    $path[] = ['l', $x, $y];
                } else {
                    $path[] = self::cubic($cur, $ctrl, [$x, $y]);
                    $ctrl = null;
                }
                $cur = [$x, $y];
            } elseif ($ctrl === null) {
                $ctrl = [$x, $y];
            } else {
                $mid = [($ctrl[0] + $x) / 2, ($ctrl[1] + $y) / 2];
                $path[] = self::cubic($cur, $ctrl, $mid);
                $cur = $mid;
                $ctrl = [$x, $y];
            }
        }
        $path[] = ['h'];

        return $path;
    }

    /** @param array{float, float} $p0 @param array{float, float} $q @param array{float, float} $p2 */
    private static function cubic(array $p0, array $q, array $p2): array
    {
        return ['c', $p0[0] + 2 / 3 * ($q[0] - $p0[0]), $p0[1] + 2 / 3 * ($q[1] - $p0[1]),
            $p2[0] + 2 / 3 * ($q[0] - $p2[0]), $p2[1] + 2 / 3 * ($q[1] - $p2[1]), $p2[0], $p2[1]];
    }

    /** Composite glyph: components placed with an offset and an optional scale or 2×2 matrix. */
    private function compositeGlyph(int $p, int $depth): array
    {
        $path = [];
        for ($n = 0; $n < 64 && --$this->componentBudget >= 0; $n++) {
            $flags = $this->u16($p);
            $gid = $this->u16($p + 2);
            $p += 4;
            if ($flags & 1) { // arguments are words
                [$a1, $a2] = [$this->i16($p), $this->i16($p + 2)];
                $p += 4;
            } else {
                [$a1, $a2] = [self::i8(ord($this->data[$p] ?? "\0")), self::i8(ord($this->data[$p + 1] ?? "\0"))];
                $p += 2;
            }
            [$a, $b, $c, $d] = [1.0, 0.0, 0.0, 1.0];
            if ($flags & 8) { // one scale
                $a = $d = $this->f2dot14($p);
                $p += 2;
            } elseif ($flags & 0x40) { // x and y scale
                $a = $this->f2dot14($p);
                $d = $this->f2dot14($p + 2);
                $p += 4;
            } elseif ($flags & 0x80) { // 2 × 2
                [$a, $b, $c, $d] = [$this->f2dot14($p), $this->f2dot14($p + 2), $this->f2dot14($p + 4), $this->f2dot14($p + 6)];
                $p += 8;
            }
            [$e, $f] = ($flags & 2) ? [(float) $a1, (float) $a2] : [0.0, 0.0]; // point matching is not supported
            foreach ($this->trueTypeOutline($gid, $depth + 1) as $seg) {
                for ($k = 1; $k + 1 < count($seg); $k += 2) {
                    [$x, $y] = [$seg[$k], $seg[$k + 1]];
                    $seg[$k] = $a * $x + $c * $y + $e;
                    $seg[$k + 1] = $b * $x + $d * $y + $f;
                }
                $path[] = $seg;
            }
            if (!($flags & 0x20)) { // no more components
                break;
            }
        }

        return $path;
    }

    private function i16(int $at): int
    {
        $v = $this->u16($at);

        return $v >= 0x8000 ? $v - 0x10000 : $v;
    }

    private static function i8(int $v): int
    {
        return $v >= 0x80 ? $v - 0x100 : $v;
    }

    private function f2dot14(int $at): float
    {
        return $this->i16($at) / 16384.0;
    }

    // ------------------------------------------------------------------ CFF

    private function parseCff(): void
    {
        [$base, $len] = $this->tables['CFF '];
        $this->cff = $base;
        $hdrSize = ord($this->data[$base + 2] ?? "\0");
        $names = new CffIndex($this->data, $base + $hdrSize);
        $tops = new CffIndex($this->data, $names->end);
        $strings = new CffIndex($this->data, $tops->end);
        $this->globalSubrs = new CffIndex($this->data, $strings->end);
        if ($tops->count < 1) {
            throw new \RuntimeException('CFF without a Top DICT');
        }
        $top = self::dict($tops->get(0));
        $charStrings = self::offset($top, 17);
        if ($charStrings === null) {
            throw new \RuntimeException('CFF without CharStrings');
        }
        $this->charStrings = new CffIndex($this->data, $base + $charStrings);
        $fdArrayAt = self::offset($top, 1236);
        if ($fdArrayAt !== null) { // CID-keyed: FDArray and FDSelect
            $fdArray = new CffIndex($this->data, $base + $fdArrayAt);
            for ($i = 0; $i < $fdArray->count; $i++) {
                $this->privates[] = $this->privateDict(self::dict($fdArray->get($i)));
            }
            $fdSelectAt = self::offset($top, 1237);
            if ($fdSelectAt !== null) {
                $at = $base + $fdSelectAt;
                $this->fdSelect = [ord($this->data[$at] ?? "\0"), $at + 1];
            }
        } else {
            $this->privates[] = $this->privateDict($top);
        }
        if ($this->privates === []) {
            $this->privates[] = [null, 0.0, 0.0];
        }
    }

    /** @param array<int, list<float|int>> $dict a Top or Font DICT @return array{?CffIndex, float, float} */
    private function privateDict(array $dict): array
    {
        $size = self::offset($dict, 18, 0);
        $off = self::offset($dict, 18, 1);
        if ($size === null || $off === null) {
            return [null, 0.0, 0.0];
        }
        $at = $this->cff + $off;
        $p = self::dict((string) substr($this->data, $at, $size));
        $subrsAt = self::offset($p, 19);
        $subrs = $subrsAt !== null ? new CffIndex($this->data, $at + $subrsAt) : null;

        return [$subrs, (float) ($p[20][0] ?? 0), (float) ($p[21][0] ?? 0)];
    }

    private function fdFor(int $gid): int
    {
        if ($this->fdSelect === null) {
            return 0;
        }
        [$format, $at] = $this->fdSelect;
        if ($format === 0) {
            return ord($this->data[$at + $gid] ?? "\0");
        }
        if ($format === 3) {
            $n = $this->u16($at);
            $lo = 0;
            $hi = $n - 1;
            while ($lo <= $hi) { // ranges: first (u16), fd (u8); sentinel after the last range
                $mid = ($lo + $hi) >> 1;
                $first = $this->u16($at + 2 + 3 * $mid);
                $next = $this->u16($at + 2 + 3 * ($mid + 1));
                if ($gid < $first) {
                    $hi = $mid - 1;
                } elseif ($gid >= $next) {
                    $lo = $mid + 1;
                } else {
                    return ord($this->data[$at + 4 + 3 * $mid] ?? "\0");
                }
            }
        }

        return 0;
    }

    /** A non-negative integer operand of a DICT operator (offsets and sizes), or null. */
    private static function offset(array $dict, int $op, int $i = 0): ?int
    {
        $v = $dict[$op][$i] ?? null;

        return (is_int($v) || is_float($v)) && $v >= 0 && $v < 0x7FFFFFFF ? (int) $v : null;
    }

    /**
     * Parses a CFF DICT: operator (12 x → 1200 + x) => operands.
     *
     * @return array<int, list<float|int>>
     */
    public static function dict(string $d): array
    {
        $out = [];
        $st = [];
        $n = strlen($d);
        $i = 0;
        while ($i < $n) {
            $b = ord($d[$i]);
            if ($b <= 21) {
                $op = $b;
                $i++;
                if ($b === 12) {
                    $op = 1200 + ord($d[$i++] ?? "\0");
                }
                $out[$op] = $st;
                $st = [];
            } elseif ($b === 28) {
                $v = (ord($d[$i + 1] ?? "\0") << 8) | ord($d[$i + 2] ?? "\0");
                $st[] = $v >= 0x8000 ? $v - 0x10000 : $v;
                $i += 3;
            } elseif ($b === 29) {
                $v = unpack('N', str_pad(substr($d, $i + 1, 4), 4, "\0"))[1];
                $st[] = $v >= 0x80000000 ? $v - 0x100000000 : $v;
                $i += 5;
            } elseif ($b === 30) {
                $i++;
                $s = '';
                while ($i < $n) {
                    $c = ord($d[$i++]);
                    foreach ([$c >> 4, $c & 15] as $nib) {
                        if ($nib === 15) {
                            break 2;
                        }
                        $s .= ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '.', 'E', 'E-', '', '-', ''][$nib];
                    }
                }
                $st[] = (float) $s;
            } elseif ($b >= 32 && $b <= 246) {
                $st[] = $b - 139;
                $i++;
            } elseif ($b >= 247 && $b <= 250) {
                $st[] = ($b - 247) * 256 + ord($d[$i + 1] ?? "\0") + 108;
                $i += 2;
            } elseif ($b >= 251 && $b <= 254) {
                $st[] = -($b - 251) * 256 - ord($d[$i + 1] ?? "\0") - 108;
                $i += 2;
            } else {
                $i++; // reserved
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ Type 2 charstrings

    private const MAX_DEPTH = 10;
    private const MAX_OPS = 100_000;

    private static function bias(?CffIndex $subrs): int
    {
        $n = $subrs?->count ?? 0;

        return $n < 1240 ? 107 : ($n < 33900 ? 1131 : 32768);
    }

    /** Runs a charstring; returns false after endchar. */
    private function run(string $code, Type2State $s, ?CffIndex $subrs, int $depth): bool
    {
        if ($depth > self::MAX_DEPTH) {
            throw new PsError('invalidfont', 'charstring subroutines nested too deeply');
        }
        $len = strlen($code);
        $i = 0;
        $st = &$s->stack;
        while ($i < $len) {
            if (++$s->ops > self::MAX_OPS) {
                throw new PsError('invalidfont', 'charstring too long');
            }
            $v = ord($code[$i++]);
            if ($v >= 32 || $v === 28) {
                if ($v === 28) {
                    $n = (ord($code[$i] ?? "\0") << 8) | ord($code[$i + 1] ?? "\0");
                    $st[] = $n >= 0x8000 ? $n - 0x10000 : $n;
                    $i += 2;
                } elseif ($v <= 246) {
                    $st[] = $v - 139;
                } elseif ($v <= 250) {
                    $st[] = ($v - 247) * 256 + ord($code[$i++] ?? "\0") + 108;
                } elseif ($v <= 254) {
                    $st[] = -($v - 251) * 256 - ord($code[$i++] ?? "\0") - 108;
                } else {
                    $n = unpack('N', str_pad(substr($code, $i, 4), 4, "\0"))[1];
                    $i += 4;
                    $st[] = ($n >= 0x80000000 ? $n - 0x100000000 : $n) / 65536.0;
                }
                if (count($st) > 513) {
                    throw new PsError('invalidfont', 'charstring stack overflow');
                }
                continue;
            }
            switch ($v) {
                case 1: // hstem
                case 3: // vstem
                case 18: // hstemhm
                case 23: // vstemhm
                    $this->stems($s, count($st));
                    $st = [];
                    break;
                case 19: // hintmask
                case 20: // cntrmask
                    if ($st !== []) {
                        $this->stems($s, count($st)); // implicit vstem
                    }
                    $st = [];
                    $i += intdiv($s->stems + 7, 8);
                    break;
                case 21: // rmoveto
                    $this->width($s, 2);
                    $this->moveTo($s, $s->x + self::arg($st, 0), $s->y + self::arg($st, 1));
                    $st = [];
                    break;
                case 22: // hmoveto
                    $this->width($s, 1);
                    $this->moveTo($s, $s->x + self::arg($st, 0), $s->y);
                    $st = [];
                    break;
                case 4: // vmoveto
                    $this->width($s, 1);
                    $this->moveTo($s, $s->x, $s->y + self::arg($st, 0));
                    $st = [];
                    break;
                case 5: // rlineto
                    for ($k = 0; $k + 1 < count($st); $k += 2) {
                        $this->lineTo($s, $s->x + $st[$k], $s->y + $st[$k + 1]);
                    }
                    $st = [];
                    break;
                case 6: // hlineto
                case 7: // vlineto
                    $horizontal = $v === 6;
                    foreach ($st as $d) {
                        $horizontal ? $this->lineTo($s, $s->x + $d, $s->y) : $this->lineTo($s, $s->x, $s->y + $d);
                        $horizontal = !$horizontal;
                    }
                    $st = [];
                    break;
                case 8: // rrcurveto
                    for ($k = 0; $k + 5 < count($st); $k += 6) {
                        $this->curve($s, $st[$k], $st[$k + 1], $st[$k + 2], $st[$k + 3], $st[$k + 4], $st[$k + 5]);
                    }
                    $st = [];
                    break;
                case 24: // rcurveline
                    $n = count($st);
                    $k = 0;
                    for (; $k + 5 < $n - 2; $k += 6) {
                        $this->curve($s, $st[$k], $st[$k + 1], $st[$k + 2], $st[$k + 3], $st[$k + 4], $st[$k + 5]);
                    }
                    if ($k + 1 < $n) {
                        $this->lineTo($s, $s->x + $st[$k], $s->y + $st[$k + 1]);
                    }
                    $st = [];
                    break;
                case 25: // rlinecurve
                    $n = count($st);
                    $k = 0;
                    for (; $k + 1 < $n - 6; $k += 2) {
                        $this->lineTo($s, $s->x + $st[$k], $s->y + $st[$k + 1]);
                    }
                    if ($k + 5 < $n) {
                        $this->curve($s, $st[$k], $st[$k + 1], $st[$k + 2], $st[$k + 3], $st[$k + 4], $st[$k + 5]);
                    }
                    $st = [];
                    break;
                case 26: // vvcurveto: dx1? {dya dxb dyb dyc}+
                    $k = 0;
                    $dx1 = 0;
                    if (count($st) % 4 === 1) {
                        $dx1 = $st[0];
                        $k = 1;
                    }
                    for (; $k + 3 < count($st); $k += 4) {
                        $this->curve($s, $dx1, $st[$k], $st[$k + 1], $st[$k + 2], 0, $st[$k + 3]);
                        $dx1 = 0;
                    }
                    $st = [];
                    break;
                case 27: // hhcurveto: dy1? {dxa dxb dyb dxc}+
                    $k = 0;
                    $dy1 = 0;
                    if (count($st) % 4 === 1) {
                        $dy1 = $st[0];
                        $k = 1;
                    }
                    for (; $k + 3 < count($st); $k += 4) {
                        $this->curve($s, $st[$k], $dy1, $st[$k + 1], $st[$k + 2], $st[$k + 3], 0);
                        $dy1 = 0;
                    }
                    $st = [];
                    break;
                case 30: // vhcurveto
                case 31: // hvcurveto
                    $horizontal = $v === 31;
                    $n = count($st);
                    for ($k = 0; $k + 3 < $n; $k += 4) {
                        $last = $n - $k === 5 ? $st[$k + 4] : 0;
                        if ($horizontal) {
                            $this->curve($s, $st[$k], 0, $st[$k + 1], $st[$k + 2], $last, $st[$k + 3]);
                        } else {
                            $this->curve($s, 0, $st[$k], $st[$k + 1], $st[$k + 2], $st[$k + 3], $last);
                        }
                        $horizontal = !$horizontal;
                    }
                    $st = [];
                    break;
                case 10: // callsubr
                case 29: // callgsubr
                    $index = $v === 10 ? $subrs : $this->globalSubrs;
                    $n = (int) array_pop($st) + self::bias($index);
                    if ($index === null || $n < 0 || $n >= $index->count) {
                        throw new PsError('invalidfont', 'bad charstring subroutine');
                    }
                    if (!$this->run($index->get($n), $s, $subrs, $depth + 1)) {
                        return false;
                    }
                    break;
                case 11: // return
                    return true;
                case 14: // endchar
                    $this->width($s, count($st) >= 4 ? 4 : 0);
                    if ($s->path !== [] && end($s->path)[0] !== 'h') {
                        $s->path[] = ['h'];
                    }
                    $st = [];

                    return false;
                case 12:
                    $e = ord($code[$i++] ?? "\0");
                    $this->escape($s, $e);
                    break;
                default:
                    $st = []; // reserved
            }
        }

        return true;
    }

    private function escape(Type2State $s, int $e): void
    {
        $st = &$s->stack;
        $a = static fn (int $k): float => (float) ($st[$k] ?? 0);
        switch ($e) {
            case 35: // flex: dx1 dy1 … dx6 dy6 fd
                $this->curve($s, $a(0), $a(1), $a(2), $a(3), $a(4), $a(5));
                $this->curve($s, $a(6), $a(7), $a(8), $a(9), $a(10), $a(11));
                break;
            case 34: // hflex: dx1 dx2 dy2 dx3 dx4 dx5 dx6
                $y0 = $s->y;
                $this->curve($s, $a(0), 0, $a(1), $a(2), $a(3), 0);
                $this->curve($s, $a(4), 0, $a(5), $y0 - $s->y, $a(6), 0);
                break;
            case 36: // hflex1: dx1 dy1 dx2 dy2 dx3 dx4 dx5 dy5 dx6
                $y0 = $s->y;
                $this->curve($s, $a(0), $a(1), $a(2), $a(3), $a(4), 0);
                $dy5 = $a(7);
                $this->curve($s, $a(5), 0, $a(6), $dy5, $a(8), $y0 - ($s->y + $dy5));
                break;
            case 37: // flex1: dx1 dy1 … dx5 dy5 d6
                $x0 = $s->x;
                $y0 = $s->y;
                $dx = $a(0) + $a(2) + $a(4) + $a(6) + $a(8);
                $dy = $a(1) + $a(3) + $a(5) + $a(7) + $a(9);
                $this->curve($s, $a(0), $a(1), $a(2), $a(3), $a(4), $a(5));
                if (abs($dx) > abs($dy)) {
                    $this->curve($s, $a(6), $a(7), $a(8), $a(9), $a(10), $y0 - ($s->y + $a(7) + $a(9)));
                } else {
                    $this->curve($s, $a(6), $a(7), $a(8), $a(9), $x0 - ($s->x + $a(6) + $a(8)), $a(10));
                }
                break;
            case 3: // and
            case 4: // or
            case 10: // add
            case 11: // sub
            case 12: // div
            case 15: // eq
            case 24: // mul
                $y = (float) array_pop($st);
                $x = (float) array_pop($st);
                $st[] = match ($e) {
                    3 => ($x != 0 && $y != 0) ? 1 : 0,
                    4 => ($x != 0 || $y != 0) ? 1 : 0,
                    10 => $x + $y,
                    11 => $x - $y,
                    12 => $y == 0 ? 0 : $x / $y,
                    15 => $x == $y ? 1 : 0,
                    24 => $x * $y,
                };

                return;
            case 5: // not
                $st[] = ((float) array_pop($st)) == 0 ? 1 : 0;

                return;
            case 9: // abs
                $st[] = abs((float) array_pop($st));

                return;
            case 14: // neg
                $st[] = -(float) array_pop($st);

                return;
            case 26: // sqrt
                $st[] = sqrt(max(0.0, (float) array_pop($st)));

                return;
            case 18: // drop
                array_pop($st);

                return;
            case 27: // dup
                $st[] = end($st) === false ? 0 : end($st);

                return;
            case 28: // exch
                $y = array_pop($st);
                $x = array_pop($st);
                $st[] = $y ?? 0;
                $st[] = $x ?? 0;

                return;
            case 29: // index
                $k = (int) array_pop($st);
                $n = count($st);
                $st[] = $st[$n - 1 - max(0, $k)] ?? 0;

                return;
            case 30: // roll
                $j = (int) array_pop($st);
                $n = (int) array_pop($st);
                if ($n > 0 && $n <= count($st)) {
                    $part = array_splice($st, -$n);
                    $j = (($j % $n) + $n) % $n;
                    $st = array_merge($st, array_slice($part, $n - $j), array_slice($part, 0, $n - $j));
                }

                return;
            case 20: // put
                $k = (int) array_pop($st);
                $s->transient[$k & 31] = array_pop($st) ?? 0;

                return;
            case 21: // get
                $k = (int) array_pop($st);
                $st[] = $s->transient[$k & 31] ?? 0;

                return;
            case 22: // ifelse
                $v2 = (float) array_pop($st);
                $v1 = (float) array_pop($st);
                $s2 = array_pop($st);
                $s1 = array_pop($st);
                $st[] = $v1 <= $v2 ? $s1 : $s2;

                return;
            case 23: // random
                $st[] = 0.5;

                return;
            default: // dotsection and reserved
        }
        $st = [];
    }

    /** The first stack-clearing operator may carry the advance width (unused: hmtx has it). */
    private function width(Type2State $s, int $args): void
    {
        if (!$s->widthDone) {
            $s->widthDone = true;
            if (count($s->stack) > $args && ($args > 0 || count($s->stack) % 2 === 1)) {
                array_shift($s->stack);
            }
        }
    }

    private function stems(Type2State $s, int $count): void
    {
        if (!$s->widthDone) {
            $s->widthDone = true;
            if ($count % 2 === 1) {
                $count--;
            }
        }
        $s->stems += intdiv($count, 2);
    }

    /** @param list<int|float> $st */
    private static function arg(array $st, int $k): float
    {
        return (float) ($st[$k] ?? 0);
    }

    private function moveTo(Type2State $s, float $x, float $y): void
    {
        if ($s->path !== [] && end($s->path)[0] !== 'h') {
            $s->path[] = ['h'];
        }
        $s->x = $x;
        $s->y = $y;
        $s->path[] = ['m', $x, $y];
    }

    private function lineTo(Type2State $s, float $x, float $y): void
    {
        $this->open($s);
        $s->x = $x;
        $s->y = $y;
        $s->path[] = ['l', $x, $y];
    }

    private function curve(Type2State $s, float $dx1, float $dy1, float $dx2, float $dy2, float $dx3, float $dy3): void
    {
        $this->open($s);
        $x1 = $s->x + $dx1;
        $y1 = $s->y + $dy1;
        $x2 = $x1 + $dx2;
        $y2 = $y1 + $dy2;
        $s->x = $x2 + $dx3;
        $s->y = $y2 + $dy3;
        $s->path[] = ['c', $x1, $y1, $x2, $y2, $s->x, $s->y];
    }

    private function open(Type2State $s): void
    {
        if ($s->path === [] || end($s->path)[0] === 'h') {
            $s->path[] = ['m', $s->x, $s->y];
        }
    }

    // ------------------------------------------------------------------ cmap

    /** @return list<array{int, int, int}> */
    private function parseCmap(): array
    {
        [$base] = $this->tables['cmap'];
        $n = $this->u16($base + 2);
        $best = null;
        $bestRank = 0;
        for ($i = 0; $i < $n; $i++) {
            $platform = $this->u16($base + 4 + 8 * $i);
            $encoding = $this->u16($base + 6 + 8 * $i);
            $off = $base + $this->u32($base + 8 + 8 * $i);
            $format = $this->u16($off);
            $rank = match (true) {
                $format === 12 && ($platform === 3 && $encoding === 10 || $platform === 0) => 3,
                $format === 4 && ($platform === 3 && $encoding === 1 || $platform === 0) => 2,
                default => 0,
            };
            if ($rank > $bestRank) {
                $best = $off;
                $bestRank = $rank;
            }
        }
        if ($best === null) {
            return [];
        }
        $groups = [];
        if ($this->u16($best) === 12) {
            $count = $this->u32($best + 12);
            for ($i = 0; $i < $count; $i++) {
                $at = $best + 16 + 12 * $i;
                if ($at + 12 > strlen($this->data)) {
                    break;
                }
                $groups[] = [$this->u32($at), $this->u32($at + 4), $this->u32($at + 8)];
            }
        } else { // format 4
            $segs = intdiv($this->u16($best + 6), 2);
            $ends = $best + 14;
            $starts = $ends + 2 * $segs + 2;
            $deltas = $starts + 2 * $segs;
            $rangeOffsets = $deltas + 2 * $segs;
            for ($i = 0; $i < $segs; $i++) {
                $start = $this->u16($starts + 2 * $i);
                $end = $this->u16($ends + 2 * $i);
                $delta = $this->u16($deltas + 2 * $i);
                $ro = $this->u16($rangeOffsets + 2 * $i);
                if ($start > $end || $start === 0xFFFF) {
                    continue;
                }
                for ($c = $start; $c <= $end; $c++) {
                    if ($ro === 0) {
                        $gid = ($c + $delta) & 0xFFFF;
                    } else {
                        $gid = $this->u16($rangeOffsets + 2 * $i + $ro + 2 * ($c - $start));
                        $gid = $gid === 0 ? 0 : ($gid + $delta) & 0xFFFF;
                    }
                    if ($gid !== 0) {
                        $groups[] = [$c, $c, $gid];
                    }
                }
            }
        }
        usort($groups, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $groups;
    }

    private function u16(int $at): int
    {
        return (ord($this->data[$at] ?? "\0") << 8) | ord($this->data[$at + 1] ?? "\0");
    }

    private function u32(int $at): int
    {
        return ($this->u16($at) << 16) | $this->u16($at + 2);
    }
}

/** A CFF INDEX, read lazily. */
final class CffIndex
{
    public readonly int $count;
    public readonly int $end;
    private int $offSize = 0;
    private int $offsets = 0;
    private int $dataBase = 0;

    public function __construct(private readonly string $data, int $at)
    {
        if ($at < 0 || $at >= strlen($data)) {
            throw new \RuntimeException('CFF INDEX outside the font');
        }
        $this->count = (ord($data[$at] ?? "\0") << 8) | ord($data[$at + 1] ?? "\0");
        if ($this->count === 0) {
            $this->end = $at + 2;

            return;
        }
        $this->offSize = ord($data[$at + 2] ?? "\0");
        if ($this->offSize < 1 || $this->offSize > 4) {
            throw new \RuntimeException('bad CFF INDEX');
        }
        $this->offsets = $at + 3;
        $this->dataBase = $this->offsets + ($this->count + 1) * $this->offSize - 1;
        $this->end = $this->dataBase + $this->offset($this->count);
    }

    public function get(int $i): string
    {
        if ($i < 0 || $i >= $this->count) {
            return '';
        }
        $a = $this->offset($i);
        $b = $this->offset($i + 1);

        return $b > $a ? (string) substr($this->data, $this->dataBase + $a, $b - $a) : '';
    }

    private function offset(int $i): int
    {
        $v = 0;
        $p = $this->offsets + $i * $this->offSize;
        for ($k = 0; $k < $this->offSize; $k++) {
            $v = ($v << 8) | ord($this->data[$p + $k] ?? "\0");
        }

        return $v;
    }
}

/** Mutable state of one Type 2 charstring run. */
final class Type2State
{
    /** @var list<int|float> */
    public array $stack = [];
    /** @var array<int, int|float> */
    public array $transient = [];
    /** @var list<array> */
    public array $path = [];
    public float $x = 0.0;
    public float $y = 0.0;
    public int $stems = 0;
    public bool $widthDone = false;
    public int $ops = 0;
}
