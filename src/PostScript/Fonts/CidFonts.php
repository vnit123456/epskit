<?php

declare(strict_types=1);

namespace Epskit\PostScript\Fonts;

use Epskit\PostScript\Interpreter;
use Epskit\PostScript\PsArray;
use Epskit\PostScript\PsDict;
use Epskit\PostScript\PsError;
use Epskit\PostScript\PsName;
use Epskit\PostScript\PsString;

/**
 * Glyphs of CIDFontType 0 fonts (PLRM 5.11.3, Adobe TN 5014): a CID selects a font dictionary in FDArray
 * and a Type 1 charstring, found either in GlyphDirectory (incrementally downloaded fonts: FDBytes of
 * FD index followed by the charstring) or through the CIDMap in GlyphData. Subroutines come from each
 * FD's Private Subrs or from the SubrMap in GlyphData.
 */
final class CidFonts
{
    /** @var \WeakMap<PsDict, CidFontState>|null */
    private static ?\WeakMap $state = null;
    /** @var \WeakMap<PsDict, CidSubstitute>|null CIDFonts drawn with a substitute OpenType font */
    private static ?\WeakMap $substitutes = null;

    /** Creates a CIDFont dictionary whose glyphs come from a substitute font (it is not defined as a resource). */
    public static function substitute(Interpreter $vm, string $name, CidSubstitute $sub, string $registry, string $ordering): PsDict
    {
        $saved = $vm->global;
        $vm->global = true;
        $info = $vm->newDict(3);
        $info->vals = ['Registry' => $vm->newString($registry), 'Ordering' => $vm->newString($ordering), 'Supplement' => 0];
        $d = $vm->newDict(12);
        $d->vals = [
            'CIDFontName' => PsName::lit($name),
            'CIDFontType' => 0,
            'FontType' => 9,
            'CIDSystemInfo' => $info,
            'FontMatrix' => $vm->newArray([1.0, 0.0, 0.0, 1.0, 0.0, 0.0]),
            'FontBBox' => $vm->newArray([-1000, -1000, 2000, 2000]),
            'CIDCount' => 65535,
            'FDArray' => $vm->newArray([]),
            'Substituted' => true,
        ];
        $vm->global = $saved;
        self::$substitutes ??= new \WeakMap();
        self::$substitutes[$d] = $sub;

        return $d;
    }

    /**
     * @return array{path: list<array>, width: array{float, float}, matrix: array<int, float>}|null glyph
     *         space outline, advance in glyph space, and the matrix from glyph space to the CIDFont's
     *         text space (the FD's FontMatrix); null when the font has no such glyph
     */
    public static function glyph(Interpreter $vm, PsDict $font, int $cid): ?array
    {
        self::$state ??= new \WeakMap();
        $st = self::$state[$font] ??= self::load($vm, $font);
        if (isset($st->glyphs[$cid])) {
            return $st->glyphs[$cid];
        }
        if (self::$substitutes !== null && isset(self::$substitutes[$font])) {
            return $st->glyphs[$cid] = self::substituteGlyph(self::$substitutes[$font], $cid);
        }
        $found = self::find($vm, $st, $font, $cid);
        if ($found === null) {
            // a CID without a glyph shows CID 0; not cached, since glyphs may still be downloaded later
            return $cid !== 0 ? self::glyph($vm, $font, 0) : null;
        }
        [$fdIndex, $code] = $found;
        $fd = $st->fds[$fdIndex] ?? $st->fds[0] ?? throw new PsError('invalidfont', 'CIDFont without FDArray');
        $g = Type1Glyphs::charstring($vm, $fd->dict, $code, self::subrs($st, $fd), $fd->lenIV);
        $g['matrix'] = $fd->matrix;
        if (count($st->glyphs) > 5000) {
            $st->glyphs = [];
        }

        return $st->glyphs[$cid] = $g;
    }

    /**
     * A glyph of the substitute font. CIDs without a glyph keep their advance but draw nothing; half-width
     * CIDs are narrowed to half an em and centred, as the collection defines them.
     *
     * @return array{path: list<array>, width: array{float, float}, matrix: array<int, float>}
     */
    private static function substituteGlyph(CidSubstitute $sub, int $cid): array
    {
        $ot = $sub->font();
        $em = (float) $ot->unitsPerEm;
        $gid = $sub->glyph($cid);
        $path = $gid === 0 ? [] : $ot->outline($gid);
        $adv = $gid === 0 ? $em : (float) $ot->advance($gid);
        if ($sub->isHalfWidth($cid) && abs($adv - $em / 2) > 0.5) {
            $scale = $adv > $em / 2 ? $em / 2 / $adv : 1.0;
            $shift = ($em / 2 - $adv * $scale) / 2;
            foreach ($path as &$seg) {
                for ($k = 1; $k + 1 < count($seg); $k += 2) {
                    $seg[$k] = $seg[$k] * $scale + $shift;
                }
            }
            unset($seg);
            $adv = $em / 2;
        }

        return ['path' => $path, 'width' => [$adv, 0.0], 'matrix' => [1 / $em, 0.0, 0.0, 1 / $em, 0.0, 0.0]];
    }

    /** @return array{int, string}|null FD index and encrypted charstring */
    private static function find(Interpreter $vm, CidFontState $st, PsDict $font, int $cid): ?array
    {
        $dir = $font->vals['GlyphDirectory'] ?? null;
        if ($dir instanceof PsDict || $dir instanceof PsArray) {
            $entry = $dir instanceof PsDict ? $vm->dictGet($dir, $cid) : ($cid >= 0 && $cid < $dir->len ? $dir->get($cid) : null);
            if (!$entry instanceof PsString || $entry->len <= $st->fdBytes) {
                return null;
            }
            $bytes = $entry->value();

            return [self::int(substr($bytes, 0, $st->fdBytes)), substr($bytes, $st->fdBytes)];
        }
        if ($cid < 0 || $cid >= $st->cidCount) {
            return null;
        }
        $entry = $st->fdBytes + $st->gdBytes;
        $at = $st->cidMapOffset + $cid * $entry;
        $rec = substr($st->data, $at, 2 * $entry);
        if (strlen($rec) < 2 * $entry) {
            return null;
        }
        $fd = self::int(substr($rec, 0, $st->fdBytes));
        $start = self::int(substr($rec, $st->fdBytes, $st->gdBytes));
        $end = self::int(substr($rec, $entry + $st->fdBytes, $st->gdBytes));
        if ($end <= $start || $end > strlen($st->data)) {
            return null;
        }

        return [$fd, substr($st->data, $start, $end - $start)];
    }

    /** @return PsArray|list<string>|null */
    private static function subrs(CidFontState $st, CidFd $fd): PsArray|array|null
    {
        if ($fd->subrs !== null) {
            return $fd->subrs;
        }
        $p = $fd->private;
        $offset = $p?->vals['SubrMapOffset'] ?? null;
        $count = $p?->vals['SubrCount'] ?? null;
        $sdBytes = $p?->vals['SDBytes'] ?? null;
        $list = [];
        if (is_int($offset) && is_int($count) && is_int($sdBytes) && $sdBytes >= 1 && $sdBytes <= 4 && $count > 0 && $count < 65536) {
            $map = substr($st->data, $offset, ($count + 1) * $sdBytes);
            for ($i = 0; $i < $count && strlen($map) >= ($i + 2) * $sdBytes; $i++) {
                $a = self::int(substr($map, $i * $sdBytes, $sdBytes));
                $b = self::int(substr($map, ($i + 1) * $sdBytes, $sdBytes));
                $list[] = $b > $a ? substr($st->data, $a, $b - $a) : '';
            }
        }

        return $fd->subrs = $list;
    }

    private static function load(Interpreter $vm, PsDict $font): CidFontState
    {
        $st = new CidFontState();
        foreach (['fdBytes' => 'FDBytes', 'gdBytes' => 'GDBytes', 'cidMapOffset' => 'CIDMapOffset', 'cidCount' => 'CIDCount'] as $prop => $key) {
            $v = $font->vals[$key] ?? null;
            if (is_int($v) && $v >= 0) {
                $st->$prop = $v;
            }
        }
        $st->fdBytes = min($st->fdBytes, 4);
        $st->gdBytes = max(1, min($st->gdBytes, 4));
        $data = $font->vals['GlyphData'] ?? null;
        if ($data instanceof PsString) {
            $st->data = $data->value();
        } elseif ($data instanceof PsArray) {
            foreach ($data->items() as $part) {
                if ($part instanceof PsString) {
                    $st->data .= $part->value();
                }
            }
        }
        $fds = $font->vals['FDArray'] ?? null;
        if ($fds instanceof PsArray) {
            foreach ($fds->items() as $i => $d) {
                if (!$d instanceof PsDict) {
                    continue;
                }
                $fd = new CidFd();
                $fd->dict = $d;
                $m = $d->vals['FontMatrix'] ?? null;
                $fd->matrix = $m instanceof PsArray && $m->len === 6 ? $vm->matrixValues($m) : [0.001, 0.0, 0.0, 0.001, 0.0, 0.0];
                $p = $d->vals['Private'] ?? null;
                if ($p instanceof PsDict) {
                    $fd->private = $p;
                    $lenIV = $p->vals['lenIV'] ?? null;
                    $fd->lenIV = is_int($lenIV) ? $lenIV : 4;
                    $subrs = $p->vals['Subrs'] ?? null;
                    $fd->subrs = $subrs instanceof PsArray ? $subrs : null;
                }
                $st->fds[$i] = $fd;
            }
        }

        return $st;
    }

    private static function int(string $bytes): int
    {
        $v = 0;
        for ($k = 0, $n = strlen($bytes); $k < $n; $k++) {
            $v = ($v << 8) | ord($bytes[$k]);
        }

        return $v;
    }
}

/** Data of one CIDFontType 0 font, built on first use. */
final class CidFontState
{
    public int $fdBytes = 1;
    public int $gdBytes = 2;
    public int $cidMapOffset = 0;
    public int $cidCount = 0;
    public string $data = '';
    /** @var array<int, CidFd> */
    public array $fds = [];
    /** @var array<int, array{path: list<array>, width: array{float, float}, matrix: array<int, float>}> */
    public array $glyphs = [];
}

/** One font dictionary of FDArray. */
final class CidFd
{
    public PsDict $dict;
    public ?PsDict $private = null;
    /** @var array<int, float> */
    public array $matrix = [0.001, 0.0, 0.0, 0.001, 0.0, 0.0];
    public int $lenIV = 4;
    /** @var PsArray|list<string>|null */
    public PsArray|array|null $subrs = null;
}
