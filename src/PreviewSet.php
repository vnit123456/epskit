<?php

declare(strict_types=1);

namespace Epskit;

/**
 * The previews found in one EPS file, best first (largest, then by source rank), plus warnings about
 * preview data that was present but could not be read.
 *
 * @implements \IteratorAggregate<int, Preview>
 */
final class PreviewSet implements \IteratorAggregate, \Countable
{
    /**
     * @param list<Preview> $previews already sorted
     * @param list<string> $warnings
     */
    public function __construct(
        public readonly array $previews,
        public readonly array $warnings = [],
    ) {
    }

    /**
     * The best preview, optionally only among decodable ones whose long side is at least $minLongSide pixels.
     * WMF previews are never returned because they cannot be converted.
     */
    public function best(int $minLongSide = 0): ?Preview
    {
        foreach ($this->previews as $p) {
            if ($p->format !== 'wmf' && $p->longSide() >= $minLongSide) {
                return $p;
            }
        }

        return null;
    }

    public function bySource(PreviewSource $source): ?Preview
    {
        foreach ($this->previews as $p) {
            if ($p->source === $source) {
                return $p;
            }
        }

        return null;
    }

    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->previews);
    }

    public function count(): int
    {
        return count($this->previews);
    }
}
