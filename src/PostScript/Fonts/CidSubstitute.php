<?php

declare(strict_types=1);

namespace Epskit\PostScript\Fonts;

/**
 * An OpenType (CFF) font drawing the glyphs of a character collection whose CIDFont is not embedded:
 * CID → Unicode comes from Adobe's cid2code.txt for the collection, Unicode → glyph from the font's cmap.
 */
final class CidSubstitute
{
    /** Half-width CIDs of Adobe-Japan1 (Roman, katakana and symbols drawn half an em wide). */
    public const JAPAN1_HALF_WIDTH = [[231, 632]];

    /** @var array<string, array<int, int>> */
    private static array $unicodeMaps = [];

    private ?OpenTypeFont $font = null;
    /** @var array<int, int>|null */
    private ?array $unicode = null;

    /**
     * @param string $fontFile OpenType font with CFF outlines (e.g. Noto Sans CJK JP)
     * @param string $cidToUnicodeFile cid2code.txt of the collection (from Adobe's cmap-resources)
     * @param list<array{int, int}> $halfWidth CID ranges drawn half an em wide (Adobe-Japan1: JAPAN1_HALF_WIDTH)
     * @param int $fontIndex font of a collection (.ttc)
     */
    public function __construct(
        public readonly string $fontFile,
        public readonly string $cidToUnicodeFile,
        public readonly array $halfWidth = [],
        public readonly int $fontIndex = 0,
    ) {
    }

    public function font(): OpenTypeFont
    {
        return $this->font ??= OpenTypeFont::load($this->fontFile, $this->fontIndex);
    }

    /** Glyph of a CID in the substitute font (0 = .notdef). */
    public function glyph(int $cid): int
    {
        $this->unicode ??= self::unicodeMap($this->cidToUnicodeFile);
        $u = $this->unicode[$cid] ?? null;

        return $u === null ? 0 : $this->font()->glyphForUnicode($u);
    }

    public function isHalfWidth(int $cid): bool
    {
        foreach ($this->halfWidth as [$lo, $hi]) {
            if ($cid >= $lo && $cid <= $hi) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reads the compact table written by tools/build-resources.php: gzip of "CIDU", the CID count
     * (32-bit big-endian) and one 32-bit code point per CID (0: none).
     *
     * @return array<int, int>
     */
    private static function compactMap(string $path): array
    {
        $data = @file_get_contents($path);
        $data = $data === false ? false : @gzdecode($data, 4_000_000);
        if ($data === false || strlen($data) < 8 || substr($data, 0, 4) !== 'CIDU') {
            throw new \RuntimeException('cannot read ' . $path);
        }
        $count = min(unpack('N', $data, 4)[1], intdiv(strlen($data) - 8, 4));
        $map = [];
        foreach (array_values(unpack('N' . $count, $data, 8)) as $cid => $u) {
            if ($u !== 0) {
                $map[$cid] = $u;
            }
        }

        return $map;
    }

    /** CID → code point for every CID that has one (used to build the compact table). @return array<int, int> */
    public static function readCid2Code(string $path): array
    {
        return self::unicodeMap($path);
    }

    /**
     * Reads cid2code.txt: a tab-separated table with a CID column and one column per encoding. The
     * Unicode columns (UTF-32 first, then UCS-2) give each CID's code point; entries marked "v" are
     * vertical forms, used only when a CID has nothing else.
     *
     * @return array<int, int>
     */
    private static function unicodeMap(string $path): array
    {
        if (isset(self::$unicodeMaps[$path])) {
            return self::$unicodeMaps[$path];
        }
        if (str_ends_with($path, '.gz')) {
            return self::$unicodeMaps[$path] = self::compactMap($path);
        }
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('cannot read ' . $path);
        }
        $columns = null;
        $map = [];
        while (($line = fgets($fh)) !== false) {
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $cells = explode("\t", rtrim($line, "\r\n"));
            if ($columns === null) {
                $utf32 = $ucs2 = [];
                foreach ($cells as $i => $h) {
                    if (str_starts_with($h, 'Uni') && str_contains($h, 'UTF32')) {
                        $utf32[] = $i;
                    } elseif (str_starts_with($h, 'Uni') && str_contains($h, 'UCS2')) {
                        $ucs2[] = $i;
                    }
                }
                $columns = array_merge($utf32, $ucs2);
                continue;
            }
            $cid = (int) $cells[0];
            $vertical = null;
            foreach ($columns as $c) {
                $cell = $cells[$c] ?? '*';
                if ($cell === '*' || $cell === '') {
                    continue;
                }
                foreach (explode(',', $cell) as $entry) {
                    $isV = str_ends_with($entry, 'v');
                    $hex = $isV ? substr($entry, 0, -1) : $entry;
                    if (!ctype_xdigit($hex)) {
                        continue;
                    }
                    if (!$isV) {
                        $map[$cid] = hexdec($hex);
                        continue 3;
                    }
                    $vertical ??= hexdec($hex);
                }
            }
            if ($vertical !== null) {
                $map[$cid] = $vertical;
            }
        }
        fclose($fh);

        return self::$unicodeMaps[$path] = $map;
    }
}
