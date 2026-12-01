<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * Shared storage of a PostScript array, with the bookkeeping used by save/restore.
 */
final class ArrBuf
{
    /** Save level at which the last snapshot was journaled. */
    public int $journaled = -1;

    /** @param list<mixed> $items */
    public function __construct(
        public array $items,
        public readonly bool $global,
        public readonly int $level,
    ) {
    }
}
