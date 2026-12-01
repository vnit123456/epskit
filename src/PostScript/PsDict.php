<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * A PostScript dictionary. Keys are encoded as PHP strings (see Interpreter::key): names and strings use
 * their text, other keys use a "\0" prefix; the original key objects of non-name keys are kept in $keyObjs.
 */
final class PsDict
{
    /** @var array<string, mixed> */
    public array $vals = [];
    /** @var array<string, mixed> */
    public array $keyObjs = [];
    public int $access = Access::UNLIMITED;
    /** Save level at which the last snapshot was journaled. */
    public int $journaled = -1;

    public function __construct(
        public int $maxLength,
        public readonly bool $global,
        public readonly int $level,
    ) {
    }

    public function count(): int
    {
        return count($this->vals);
    }
}
