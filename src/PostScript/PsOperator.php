<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * A built-in operator.
 */
final class PsOperator
{
    public function __construct(
        public readonly string $name,
        public readonly \Closure $fn,
        public readonly bool $exec = true,
    ) {
    }

    public function with(bool $exec): self
    {
        return $exec === $this->exec ? $this : new self($this->name, $this->fn, $exec);
    }
}
