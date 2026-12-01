<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * Shared storage of a PostScript string: every string object made by getinterval refers to the same buffer.
 */
final class StrBuf
{
    public function __construct(public string $data)
    {
    }
}
