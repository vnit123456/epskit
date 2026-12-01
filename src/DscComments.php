<?php

declare(strict_types=1);

namespace Epskit;

/**
 * Header comments of a PostScript section, following the Document Structuring Conventions 3.0.
 *
 * Keys are stored without the leading "%%" (for example "Creator", "BoundingBox"); comments that start
 * with a single "%" (for example "%AI8_CreatorVersion") keep one "%" removed as well ("AI8_CreatorVersion").
 * Values are the raw bytes of the comment (no charset conversion). "%%+" continuation lines are joined
 * with a space, and "(atend)" values are resolved from the trailer.
 */
final class DscComments
{
    /** Bytes scanned at most for the header and the trailer. */
    private const HEADER_LIMIT = 1048576;
    private const TRAILER_LIMIT = 65536;

    /** @param array<string, string> $values */
    private function __construct(
        private readonly string $firstLine,
        private readonly array $values,
    ) {
    }

    public static function parse(string $postScript): self
    {
        $head = substr($postScript, 0, self::HEADER_LIMIT);
        $lines = preg_split('/\r\n|\r|\n/', $head) ?: [];
        $firstLine = $lines[0] ?? '';
        $values = [];
        $last = null;
        $count = count($lines);
        for ($i = 1; $i < $count; $i++) {
            $line = $lines[$i];
            if ($line === '' || trim($line) === '') {
                continue;
            }
            if ($line[0] !== '%') {
                break;
            }
            if (str_starts_with($line, '%%EndComments')) {
                break;
            }
            if (str_starts_with($line, '%%+')) {
                if ($last !== null) {
                    $values[$last] .= ' ' . trim(substr($line, 3));
                }
                continue;
            }
            if (preg_match('/^%%?([A-Za-z0-9_]+):?[ \t]*(.*)$/', $line, $m) === 1) {
                $last = $m[1];
                if (!array_key_exists($last, $values)) {
                    $values[$last] = rtrim($m[2]);
                } else {
                    $last = null; // later duplicates are ignored, so are their continuations
                }
            }
        }

        if (in_array('(atend)', $values, true)) {
            $trailer = self::trailerValues($postScript);
            foreach ($values as $key => $value) {
                if ($value === '(atend)' && isset($trailer[$key])) {
                    $values[$key] = $trailer[$key];
                }
            }
        }

        return new self($firstLine, $values);
    }

    /** @return array<string, string> */
    private static function trailerValues(string $postScript): array
    {
        $tail = substr($postScript, -self::TRAILER_LIMIT);
        $pos = strrpos($tail, '%%Trailer');
        if ($pos === false) {
            return [];
        }
        $out = [];
        preg_match_all('/^%%([A-Za-z0-9_]+):[ \t]*(.*?)[ \t]*$/m', str_replace("\r", "\n", substr($tail, $pos)), $all, PREG_SET_ORDER);
        foreach ($all as $m) {
            $out[$m[1]] = $m[2]; // the last occurrence wins
        }

        return $out;
    }

    /** First line of the section, for example "%!PS-Adobe-3.0 EPSF-3.0". */
    public function firstLine(): string
    {
        return $this->firstLine;
    }

    /** True when the first line declares EPSF conformance. */
    public function isEpsf(): bool
    {
        return preg_match('/\bEPSF-\d/', $this->firstLine) === 1;
    }

    public function get(string $key): ?string
    {
        return $this->values[$key] ?? null;
    }

    /** @return array<string, string> */
    public function all(): array
    {
        return $this->values;
    }

    public function creator(): ?string
    {
        return $this->get('Creator');
    }

    public function languageLevel(): ?int
    {
        $v = $this->get('LanguageLevel');

        return $v !== null && preg_match('/^\d+/', $v, $m) === 1 ? (int) $m[0] : null;
    }

    /**
     * Bounding box in PostScript points [llx, lly, urx, ury]; %%HiResBoundingBox wins over %%BoundingBox.
     *
     * @return array{float, float, float, float}|null
     */
    public function boundingBox(): ?array
    {
        foreach (['HiResBoundingBox', 'BoundingBox'] as $key) {
            $v = $this->get($key);
            if ($v === null) {
                continue;
            }
            $n = preg_split('/\s+/', trim($v)) ?: [];
            if (count($n) === 4 && array_filter($n, 'is_numeric') === $n) {
                return [(float) $n[0], (float) $n[1], (float) $n[2], (float) $n[3]];
            }
        }

        return null;
    }
}
