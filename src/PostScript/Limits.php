<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * Resource limits that protect the host from hostile or broken input.
 */
final class Limits
{
    public function __construct(
        public readonly int $operations = 50_000_000,
        public readonly float $seconds = 30.0,
        public readonly int $memoryBytes = 512 * 1024 * 1024,
        public readonly int $operandStack = 100_000,
        public readonly int $dictStack = 1_000,
        public readonly int $execStack = 10_000,
        public readonly int $stringLength = 16 * 1024 * 1024,
        public readonly int $arrayLength = 1_000_000,
        public readonly int $dictLength = 1_000_000,
        public readonly int $saveDepth = 100,
    ) {
    }
}
