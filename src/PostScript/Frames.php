<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * Execution stack entries. Kept in one file because they are tiny and only used by the interpreter;
 * loaded explicitly by Interpreter.php.
 */
final class ProcFrame
{
    public int $pc = 0;

    public function __construct(
        public readonly ArrBuf $buf,
        public readonly int $off,
        public readonly int $len,
    ) {
    }
}

final class FileFrame
{
    public function __construct(public readonly PsFile $file)
    {
    }
}

/** for, repeat, loop and forall in progress. */
final class LoopFrame
{
    public const REPEAT = 1;
    public const FOR = 2;
    public const LOOP = 3;
    public const FORALL_ARRAY = 4;
    public const FORALL_STRING = 5;
    public const FORALL_DICT = 6;
    public const FORALL_LIST = 7; // a PHP list of argument groups (pathforall, resourceforall…)

    public function __construct(
        public readonly int $kind,
        public readonly mixed $proc,
        public mixed $a = null,
        public mixed $b = null,
        public mixed $c = null,
        public int $i = 0,
    ) {
    }
}

/** Marks a stopped context. */
final class StoppedFrame
{
}

/** Boundary of a nested interpreter run started from PHP code (Interpreter::callProc). */
final class BarrierFrame
{
}

/** Runs a PHP callback when popped normally or unwound by stop. */
final class CallbackFrame
{
    public function __construct(public readonly \Closure $fn)
    {
    }
}

/** The object returned by save. */
final class PsSave
{
    public bool $valid = true;

    /** @param list<GraphicsState> $gstack */
    public function __construct(
        public readonly int $level,
        public readonly GraphicsState $gs,
        public readonly array $gstack,
        public readonly bool $global,
    ) {
    }
}

/** The value of a font's FID entry. */
final class PsFontId
{
}

/** A gstate object (gstate, currentgstate, setgstate). */
final class PsGState
{
    public function __construct(public GraphicsState $gs)
    {
    }
}
