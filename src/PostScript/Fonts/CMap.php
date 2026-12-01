<?php

declare(strict_types=1);

namespace Epskit\PostScript\Fonts;

use Epskit\PostScript\Interpreter;
use Epskit\PostScript\Ops\ResourceOps;
use Epskit\PostScript\PsArray;
use Epskit\PostScript\PsDict;
use Epskit\PostScript\PsError;
use Epskit\PostScript\PsName;
use Epskit\PostScript\PsString;

/**
 * A CMap (PLRM 5.11.4) as built by the CIDInit procedure set: splits a string into character codes using
 * the codespace ranges and maps each code to a CID (cidrange / cidchar, then notdefrange / notdefchar,
 * then CID 0). Mappings of a parent CMap (usecmap) apply when the CMap itself has none for a code.
 */
final class CMap
{
    private const MAX_PARENTS = 8;

    /** @var \WeakMap<PsDict, self>|null */
    private static ?\WeakMap $cache = null;

    /** @var list<array{string, string}> codespace ranges: [low, high] byte strings of equal length */
    private array $spaces = [];
    /** @var array<string, int> code bytes => CID */
    private array $chars = [];
    /** @var array<int, list<array{int, int, int}>> per code length: [low, high, first CID], sorted by low */
    private array $ranges = [];
    /** @var array<string, int> */
    private array $notdefChars = [];
    /** @var array<int, list<array{int, int, int}>> */
    private array $notdefRanges = [];
    private ?self $parent = null;
    public int $wmode = 0;

    public static function of(Interpreter $vm, PsDict $dict, int $depth = 0): self
    {
        self::$cache ??= new \WeakMap();
        if (isset(self::$cache[$dict])) {
            return self::$cache[$dict];
        }
        $m = new self();
        foreach (self::pairs($dict, 'CodeSpaceRange', 2) as [$lo, $hi]) {
            if (is_string($lo) && is_string($hi) && strlen($lo) === strlen($hi) && strlen($lo) >= 1 && strlen($lo) <= 4) {
                $m->spaces[] = [$lo, $hi];
            }
        }
        foreach (self::pairs($dict, 'CIDChar', 2) as [$code, $cid]) {
            if (is_string($code) && is_int($cid) && !isset($m->chars[$code])) {
                $m->chars[$code] = $cid;
            }
        }
        foreach (self::pairs($dict, 'NotdefChar', 2) as [$code, $cid]) {
            if (is_string($code) && is_int($cid)) {
                $m->notdefChars[$code] = $cid;
            }
        }
        $m->ranges = self::ranges(self::pairs($dict, 'CIDRange', 3));
        $m->notdefRanges = self::ranges(self::pairs($dict, 'NotdefRange', 3));
        $wmode = $dict->vals['WMode'] ?? 0;
        $m->wmode = is_int($wmode) ? $wmode : 0;

        $use = $dict->vals['UseCMap'] ?? null;
        if ($use !== null && $depth < self::MAX_PARENTS) {
            $parent = $use instanceof PsDict ? $use : ResourceOps::tryFind($vm, $use, 'CMap');
            if ($parent instanceof PsDict && $parent !== $dict) {
                $m->parent = self::of($vm, $parent, $depth + 1);
                if (!isset($dict->vals['WMode'])) {
                    $m->wmode = $m->parent->wmode;
                }
            }
        }

        return self::$cache[$dict] = $m;
    }

    /**
     * Splits $bytes into codes.
     *
     * @return list<array{int, int, int}> [code as a number, CID, code length in bytes]
     */
    public function decode(string $bytes): array
    {
        $out = [];
        $n = strlen($bytes);
        $i = 0;
        while ($i < $n) {
            $len = 0;
            for ($l = 1; $l <= 4 && $i + $l <= $n; $l++) {
                if ($this->inCodespace(substr($bytes, $i, $l))) {
                    $len = $l;
                    break;
                }
            }
            if ($len === 0) {
                // no codespace range matches: consume as many bytes as the shortest range whose first
                // byte matches (or one byte) and use CID 0
                $len = min($n - $i, $this->partialLength($bytes[$i]));
                $out[] = [self::number(substr($bytes, $i, $len)), 0, $len];
                $i += $len;
                continue;
            }
            $code = substr($bytes, $i, $len);
            $out[] = [self::number($code), $this->cid($code) ?? $this->notdef($code) ?? 0, $len];
            $i += $len;
        }

        return $out;
    }

    private function inCodespace(string $code): bool
    {
        $len = strlen($code);
        foreach ($this->allSpaces() as [$lo, $hi]) {
            if (strlen($lo) !== $len) {
                continue;
            }
            for ($k = 0; $k < $len; $k++) {
                if ($code[$k] < $lo[$k] || $code[$k] > $hi[$k]) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    private function partialLength(string $first): int
    {
        $best = 0;
        foreach ($this->allSpaces() as [$lo, $hi]) {
            if ($first >= $lo[0] && $first <= $hi[0] && ($best === 0 || strlen($lo) < $best)) {
                $best = strlen($lo);
            }
        }

        return max(1, $best);
    }

    /** @return list<array{string, string}> */
    private function allSpaces(): array
    {
        return $this->spaces !== [] || $this->parent === null ? $this->spaces : $this->parent->allSpaces();
    }

    private function cid(string $code): ?int
    {
        if (isset($this->chars[$code])) {
            return $this->chars[$code];
        }
        $r = self::inRanges($this->ranges, $code, true);

        return $r ?? $this->parent?->cid($code);
    }

    private function notdef(string $code): ?int
    {
        if (isset($this->notdefChars[$code])) {
            return $this->notdefChars[$code];
        }

        return self::inRanges($this->notdefRanges, $code, false) ?? $this->parent?->notdef($code);
    }

    /**
     * @param array<int, list<array{int, int, int}>> $ranges
     * @param bool $increment cidrange: consecutive CIDs; notdefrange: one CID for the whole range
     */
    private static function inRanges(array $ranges, string $code, bool $increment): ?int
    {
        $list = $ranges[strlen($code)] ?? null;
        if ($list === null) {
            return null;
        }
        $v = self::number($code);
        $lo = 0;
        $hi = count($list) - 1;
        $found = -1;
        while ($lo <= $hi) { // last range whose low end is <= $v
            $mid = ($lo + $hi) >> 1;
            if ($list[$mid][0] <= $v) {
                $found = $mid;
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }
        for ($k = $found; $k >= 0 && $k > $found - 4; $k--) { // tolerate a few overlapping ranges
            if ($v >= $list[$k][0] && $v <= $list[$k][1]) {
                return $increment ? $list[$k][2] + $v - $list[$k][0] : $list[$k][2];
            }
        }

        return null;
    }

    /**
     * @param list<list<mixed>> $triples
     * @return array<int, list<array{int, int, int}>>
     */
    private static function ranges(array $triples): array
    {
        $out = [];
        foreach ($triples as [$lo, $hi, $cid]) {
            if (is_string($lo) && is_string($hi) && strlen($lo) === strlen($hi) && strlen($lo) >= 1 && strlen($lo) <= 4 && is_int($cid)) {
                $out[strlen($lo)][] = [self::number($lo), self::number($hi), $cid];
            }
        }
        foreach ($out as &$list) {
            usort($list, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        }

        return $out;
    }

    /**
     * The flat operand list stored by end… operators, cut into groups of $width (strings as byte strings).
     *
     * @return list<list<mixed>>
     */
    private static function pairs(PsDict $dict, string $key, int $width): array
    {
        $a = $dict->vals[$key] ?? null;
        if (!$a instanceof PsArray) {
            return [];
        }
        $items = array_map(static fn ($v) => $v instanceof PsString ? $v->value() : $v, $a->items());

        return array_chunk($items, $width);
    }

    public static function number(string $code): int
    {
        $v = 0;
        for ($k = 0, $n = strlen($code); $k < $n; $k++) {
            $v = ($v << 8) | ord($code[$k]);
        }

        return $v;
    }

    /** The CMap of a Type 0 font, or null (with the reason in an exception) when it is not usable. */
    public static function ofFont(Interpreter $vm, PsDict $font): self
    {
        $cmap = $font->vals['CMap'] ?? null;
        if ($cmap instanceof PsName || $cmap instanceof PsString) {
            $cmap = ResourceOps::tryFind($vm, $cmap, 'CMap');
        }
        if (!$cmap instanceof PsDict) {
            throw new PsError('invalidfont', 'Type 0 font without a CMap');
        }

        return self::of($vm, $cmap);
    }
}
