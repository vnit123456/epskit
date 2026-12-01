<?php

declare(strict_types=1);

namespace Epskit;

/**
 * Base exception for every error raised by epskit (malformed input, unsupported feature, limit exceeded).
 */
class EpskitException extends \RuntimeException
{
}
