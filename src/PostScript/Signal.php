<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * Internal control-flow signals that unwind PHP frames: "stop" crossing a nested call, "quit", and
 * fatal conditions (uncaught error, resource limit) that end the job.
 */
final class Signal extends \Exception
{
    public const STOP = 'stop';
    public const QUIT = 'quit';
    public const FATAL = 'fatal';
    public const LIMIT = 'limit';

    public function __construct(public readonly string $kind, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $kind);
    }
}
