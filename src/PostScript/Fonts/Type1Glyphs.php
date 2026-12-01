<?php

declare(strict_types=1);

namespace Epskit\PostScript\Fonts;

use Epskit\PostScript\Encodings;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\PsArray;
use Epskit\PostScript\PsDict;
use Epskit\PostScript\PsError;
use Epskit\PostScript\PsString;

/**
 * Type 1 charstring interpreter (Adobe Type 1 Font Format, chapter 6): turns a glyph's encrypted
 * charstring into an outline in glyph space, plus its advance width. Hints are ignored; flex and hint
 * replacement OtherSubrs are handled as the specification describes; seac builds accented glyphs.
 */
final class Type1Glyphs
{
    private const MAX_DEPTH = 10;
    private const MAX_OPS = 100_000;

    /**
     * Glyphs per CharStrings dictionary. A WeakMap, not object ids: an id is reused by a new object once
     * the old one is freed, which would return another font's glyphs.
     *
     * @var \WeakMap<PsDict, array<string, array{path: list<array>, width: array{float, float}}>>|null
     */
    private static ?\WeakMap $cache = null;

    /**
     * @return array{path: list<array>, width: array{float, float}}|null null when the glyph has no charstring
     */
    public static function glyph(Interpreter $vm, PsDict $font, string $name): ?array
    {
        $charStrings = $font->vals['CharStrings'] ?? null;
        if (!$charStrings instanceof PsDict) {
            return null;
        }
        self::$cache ??= new \WeakMap();
        $glyphs = self::$cache[$charStrings] ?? [];
        if (isset($glyphs[$name])) {
            return $glyphs[$name];
        }
        $cs = $charStrings->vals[$name] ?? null;
        if (!$cs instanceof PsString) {
            return null;
        }
        $private = $font->vals['Private'] ?? null;
        $lenIV = $private instanceof PsDict && is_int($private->vals['lenIV'] ?? null) ? $private->vals['lenIV'] : 4;
        $subrs = $private instanceof PsDict && ($private->vals['Subrs'] ?? null) instanceof PsArray ? $private->vals['Subrs'] : null;

        $g = self::charstring($vm, $font, $cs->value(), $subrs, $lenIV);
        if (count($glyphs) > 5000) {
            $glyphs = [];
        }
        $glyphs[$name] = $g;
        self::$cache[$charStrings] = $glyphs;

        return $g;
    }

    /**
     * Outline and advance width of one encrypted charstring.
     *
     * @param PsArray|list<string>|null $subrs the Private Subrs (encrypted like the charstring)
     * @return array{path: list<array>, width: array{float, float}}
     */
    public static function charstring(Interpreter $vm, PsDict $font, string $encrypted, PsArray|array|null $subrs, int $lenIV): array
    {
        $state = new Type1State();
        self::run(self::decrypt($encrypted, $lenIV), $state, $subrs, $lenIV, 0, $font, $vm);

        return ['path' => $state->path, 'width' => [$state->wx, $state->wy]];
    }

    /** Charstring decryption: r = 4330, c1 = 52845, c2 = 22719; the first lenIV bytes are discarded. */
    public static function decrypt(string $data, int $lenIV): string
    {
        if ($lenIV < 0) {
            return $data;
        }
        $r = 4330;
        $out = '';
        $len = strlen($data);
        for ($i = 0; $i < $len; $i++) {
            $c = ord($data[$i]);
            $out .= chr($c ^ ($r >> 8));
            $r = (($c + $r) * 52845 + 22719) & 0xFFFF;
        }

        return substr($out, $lenIV);
    }

    /** @param PsArray|list<string>|null $subrs */
    private static function run(string $code, Type1State $s, PsArray|array|null $subrs, int $lenIV, int $depth, PsDict $font, Interpreter $vm): bool
    {
        if ($depth > self::MAX_DEPTH) {
            throw new PsError('invalidfont', 'charstring subroutines nested too deeply');
        }
        $len = strlen($code);
        $i = 0;
        while ($i < $len) {
            if (++$s->ops > self::MAX_OPS) {
                throw new PsError('invalidfont', 'charstring too long');
            }
            $v = ord($code[$i++]);
            if ($v >= 32) {
                if ($v <= 246) {
                    $s->stack[] = $v - 139;
                } elseif ($v <= 250) {
                    $s->stack[] = ($v - 247) * 256 + ord($code[$i++] ?? "\0") + 108;
                } elseif ($v <= 254) {
                    $s->stack[] = -($v - 251) * 256 - ord($code[$i++] ?? "\0") - 108;
                } else {
                    $n = unpack('N', str_pad(substr($code, $i, 4), 4, "\0"))[1];
                    $i += 4;
                    $s->stack[] = $n >= 0x80000000 ? $n - 0x100000000 : $n;
                }
                continue;
            }
            $st = &$s->stack;
            switch ($v) {
                case 13: // hsbw
                    $s->sbx = (float) ($st[0] ?? 0);
                    $s->wx = (float) ($st[1] ?? 0);
                    $s->wy = 0.0;
                    $s->x = $s->sbx;
                    $s->y = 0.0;
                    $st = [];
                    break;
                case 21: // rmoveto
                    self::moveBy($s, (float) ($st[0] ?? 0), (float) ($st[1] ?? 0));
                    $st = [];
                    break;
                case 22: // hmoveto
                    self::moveBy($s, (float) ($st[0] ?? 0), 0.0);
                    $st = [];
                    break;
                case 4: // vmoveto
                    self::moveBy($s, 0.0, (float) ($st[0] ?? 0));
                    $st = [];
                    break;
                case 5: // rlineto
                    self::lineBy($s, (float) ($st[0] ?? 0), (float) ($st[1] ?? 0));
                    $st = [];
                    break;
                case 6: // hlineto
                    self::lineBy($s, (float) ($st[0] ?? 0), 0.0);
                    $st = [];
                    break;
                case 7: // vlineto
                    self::lineBy($s, 0.0, (float) ($st[0] ?? 0));
                    $st = [];
                    break;
                case 8: // rrcurveto
                    $a = array_map('floatval', array_pad($st, 6, 0));
                    self::curveBy($s, $a[0], $a[1], $a[2], $a[3], $a[4], $a[5]);
                    $st = [];
                    break;
                case 30: // vhcurveto
                    $a = array_map('floatval', array_pad($st, 4, 0));
                    self::curveBy($s, 0.0, $a[0], $a[1], $a[2], $a[3], 0.0);
                    $st = [];
                    break;
                case 31: // hvcurveto
                    $a = array_map('floatval', array_pad($st, 4, 0));
                    self::curveBy($s, $a[0], 0.0, $a[1], $a[2], 0.0, $a[3]);
                    $st = [];
                    break;
                case 9: // closepath
                    if ($s->path !== [] && end($s->path)[0] !== 'h') {
                        $s->path[] = ['h'];
                    }
                    $st = [];
                    break;
                case 14: // endchar
                    $st = [];

                    return false;
                case 10: // callsubr
                    $n = (int) array_pop($st);
                    $sub = $subrs instanceof PsArray ? ($n >= 0 && $n < $subrs->len ? $subrs->get($n) : null) : ($subrs[$n] ?? null);
                    $sub = $sub instanceof PsString ? $sub->value() : $sub;
                    if (!is_string($sub)) {
                        throw new PsError('invalidfont', 'bad subroutine ' . $n);
                    }
                    if (!self::run(self::decrypt($sub, $lenIV), $s, $subrs, $lenIV, $depth + 1, $font, $vm)) {
                        return false; // endchar inside a subroutine
                    }
                    break;
                case 11: // return
                    return true;
                case 1: // hstem
                case 3: // vstem
                    $st = [];
                    break;
                case 12:
                    $e = ord($code[$i++] ?? "\0");
                    switch ($e) {
                        case 0: // dotsection
                        case 1: // vstem3
                        case 2: // hstem3
                            $st = [];
                            break;
                        case 7: // sbw
                            $s->sbx = (float) ($st[0] ?? 0);
                            $sby = (float) ($st[1] ?? 0);
                            $s->wx = (float) ($st[2] ?? 0);
                            $s->wy = (float) ($st[3] ?? 0);
                            $s->x = $s->sbx;
                            $s->y = $sby;
                            $st = [];
                            break;
                        case 12: // div
                            $b = (float) array_pop($st);
                            $a = (float) array_pop($st);
                            $st[] = $b == 0 ? 0.0 : $a / $b;
                            break;
                        case 6: // seac
                            [$asb, $adx, $ady, $bchar, $achar] = array_map('floatval', array_pad($st, 5, 0));
                            $st = [];
                            self::seac($s, $vm, $font, $asb, $adx, $ady, (int) $bchar, (int) $achar);

                            return false;
                        case 16: // callothersubr
                            $other = (int) array_pop($st);
                            $n = (int) array_pop($st);
                            $args = $n > 0 ? array_splice($st, -$n) : [];
                            self::otherSubr($s, $other, $args);
                            break;
                        case 17: // pop
                            $st[] = array_pop($s->psStack) ?? 0;
                            break;
                        case 33: // setcurrentpoint
                            $s->x = (float) ($st[0] ?? 0);
                            $s->y = (float) ($st[1] ?? 0);
                            $st = [];
                            break;
                        default:
                            $st = [];
                    }
                    break;
                default:
                    $st = []; // reserved command: ignore
            }
            unset($st);
        }

        return true;
    }

    private static function moveBy(Type1State $s, float $dx, float $dy): void
    {
        $s->x += $dx;
        $s->y += $dy;
        if ($s->flex) {
            $s->flexPoints[] = [$s->x, $s->y];

            return;
        }
        if ($s->path !== [] && end($s->path)[0] !== 'h') {
            $s->path[] = ['h']; // contours are closed before a new one starts
        }
        $s->path[] = ['m', $s->x, $s->y];
    }

    private static function lineBy(Type1State $s, float $dx, float $dy): void
    {
        self::ensureOpen($s);
        $s->x += $dx;
        $s->y += $dy;
        $s->path[] = ['l', $s->x, $s->y];
    }

    private static function curveBy(Type1State $s, float $dx1, float $dy1, float $dx2, float $dy2, float $dx3, float $dy3): void
    {
        self::ensureOpen($s);
        $x1 = $s->x + $dx1;
        $y1 = $s->y + $dy1;
        $x2 = $x1 + $dx2;
        $y2 = $y1 + $dy2;
        $s->x = $x2 + $dx3;
        $s->y = $y2 + $dy3;
        $s->path[] = ['c', $x1, $y1, $x2, $y2, $s->x, $s->y];
    }

    /** A drawing command after closepath (or without moveto) starts at the current point. */
    private static function ensureOpen(Type1State $s): void
    {
        if ($s->path === [] || end($s->path)[0] === 'h') {
            $s->path[] = ['m', $s->x, $s->y];
        }
    }

    /** @param list<int|float> $args */
    private static function otherSubr(Type1State $s, int $other, array $args): void
    {
        switch ($other) {
            case 1: // start flex
                $s->flex = true;
                $s->flexPoints = [];
                break;
            case 2: // flex point (already recorded by rmoveto)
                break;
            case 0: // end flex: two curves from the 7 recorded points (the first is the reference point)
                $s->flex = false;
                $p = $s->flexPoints;
                if (count($p) >= 7) {
                    self::ensureOpen($s);
                    $s->path[] = ['c', $p[1][0], $p[1][1], $p[2][0], $p[2][1], $p[3][0], $p[3][1]];
                    $s->path[] = ['c', $p[4][0], $p[4][1], $p[5][0], $p[5][1], $p[6][0], $p[6][1]];
                    $s->x = $p[6][0];
                    $s->y = $p[6][1];
                }
                $s->psStack[] = $args[2] ?? $s->y;
                $s->psStack[] = $args[1] ?? $s->x;
                break;
            case 3: // hint replacement: the subroutine number comes back for callsubr
                $s->psStack[] = 3;
                break;
            default:
                foreach (array_reverse($args) as $a) {
                    $s->psStack[] = $a;
                }
        }
    }

    /** seac: an accented glyph made of two StandardEncoding glyphs. */
    private static function seac(Type1State $s, Interpreter $vm, PsDict $font, float $asb, float $adx, float $ady, int $bchar, int $achar): void
    {
        $std = Encodings::standard();
        $base = self::glyph($vm, $font, $std[$bchar] ?? '.notdef');
        $accent = self::glyph($vm, $font, $std[$achar] ?? '.notdef');
        $path = $base['path'] ?? [];
        if ($accent !== null) {
            $dx = $adx - $asb + $s->sbx;
            foreach ($accent['path'] as $seg) {
                for ($k = 1; $k + 1 < count($seg); $k += 2) {
                    $seg[$k] += $dx;
                    $seg[$k + 1] += $ady;
                }
                $path[] = $seg;
            }
        }
        $s->path = $path;
    }
}

/** Mutable state of one charstring run. */
final class Type1State
{
    /** @var list<int|float> */
    public array $stack = [];
    /** @var list<int|float> results of OtherSubrs, read back by pop */
    public array $psStack = [];
    /** @var list<array> */
    public array $path = [];
    public float $x = 0.0;
    public float $y = 0.0;
    public float $sbx = 0.0;
    public float $wx = 0.0;
    public float $wy = 0.0;
    public bool $flex = false;
    /** @var list<array{float, float}> */
    public array $flexPoints = [];
    public int $ops = 0;
}
