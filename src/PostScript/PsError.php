<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * A PostScript error raised by an operator (typecheck, rangecheck, undefined…). The interpreter turns it into
 * a call of the matching errordict handler, so PostScript code can catch it with stopped.
 */
final class PsError extends \Exception
{
    public function __construct(public readonly string $errorName, string $detail = '')
    {
        parent::__construct($detail !== '' ? $errorName . ': ' . $detail : $errorName);
    }
}
