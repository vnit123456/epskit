<?php

declare(strict_types=1);

namespace Epskit\PostScript;

require_once __DIR__ . '/Frames.php';

/**
 * A PostScript (LanguageLevel 3) interpreter written from the PostScript Language Reference, 3rd edition.
 *
 * It keeps the operand, dictionary and execution stacks, runs a non-recursive execution loop, implements
 * the error machinery (errordict, $error, stop/stopped) and save/restore, and sends painting operations to
 * a Device. It never touches the host file system and enforces limits on operations, time, stack depths
 * and object sizes.
 */
final class Interpreter
{
    /** @var list<mixed> operand stack */
    public array $o = [];
    /** @var list<PsDict> dictionary stack */
    public array $d = [];
    /** @var list<object> execution stack */
    public array $e = [];

    public PsDict $systemdict;
    public PsDict $globaldict;
    public PsDict $userdict;
    public PsDict $errordict;
    public PsDict $dollarError;
    public PsDict $statusdict;
    public PsDict $internaldict;
    public PsDict $fontDirectory;
    public PsDict $globalFontDirectory;
    /** @var array<string, PsDict> resource instances per category */
    public array $resources = [];
    public PsDict $pageDevice;
    public PsDict $userParams;
    public PsDict $systemParams;

    public GraphicsState $gs;
    /** @var list<GraphicsState> */
    public array $gstack = [];
    public Device $device;

    public bool $global = false;
    public bool $packing = false;
    public int $saveLevel = 0;
    /** @var array<int, list<array>> undo records per save level */
    private array $journal = [];
    /** @var list<PsSave> */
    private array $saves = [];

    /** Text written to %stdout / %stderr (capped). */
    public string $output = '';
    public int $opCount = 0;
    /** @var array{error: string, command: string, offset: int|null}|null */
    public ?array $failure = null;
    /** @var array<string, string> */
    public array $warnings = [];
    /** @var array{float, float}|null glyph width set by setcachedevice / setcharwidth inside a Type 3 glyph */
    public ?array $charWidth = null;
    /** When true, every PostScript error (including ones caught by stopped) is logged in $errorLog. */
    public bool $traceErrors = false;
    /** @var list<string> */
    public array $errorLog = [];

    private const MAX_CALL_DEPTH = 48;
    private int $callDepth = 0;
    /** @var list<mixed> operands popped by the running operator (restored if it fails) */
    private array $popped = [];
    private float $deadline;
    private PsFile $stdout;

    public function __construct(
        ?Device $device = null,
        public readonly Limits $limits = new Limits(),
        public readonly FontResources $fontResources = new FontResources(),
    ) {
        $this->device = $device ?? new NullDevice();
        $this->deadline = microtime(true) + $limits->seconds;
        $this->gs = new GraphicsState();
        $this->global = true;
        $this->systemdict = $this->newDict(512);
        $this->globaldict = $this->newDict(64);
        $this->statusdict = $this->newDict(64);
        $this->internaldict = $this->newDict(16);
        $this->globalFontDirectory = $this->newDict(64);
        $this->global = false;
        $this->userdict = $this->newDict(256);
        $this->errordict = $this->newDict(64);
        $this->dollarError = $this->newDict(16);
        $this->fontDirectory = $this->newDict(64);
        $this->pageDevice = $this->newDict(32);
        $this->userParams = $this->newDict(16);
        $this->systemParams = $this->newDict(16);
        $this->stdout = new PsFile('%stdout', null, null, function (string $s): void {
            if (strlen($this->output) < 65536) {
                $this->output .= $s;
            }
        });

        Ops\StackOps::install($this);
        Ops\MathOps::install($this);
        Ops\CompositeOps::install($this);
        Ops\ControlOps::install($this);
        Ops\TypeOps::install($this);
        Ops\DictOps::install($this);
        Ops\FileOps::install($this);
        Ops\VmOps::install($this);
        Ops\MiscOps::install($this);
        Ops\ResourceOps::install($this);
        Ops\GraphicsOps::install($this);
        Ops\PathOps::install($this);
        Ops\PaintOps::install($this);
        Ops\FontOps::install($this);
        Ops\DeviceOps::install($this);

        $this->d = [$this->systemdict, $this->globaldict, $this->userdict];
        $this->systemdict->access = Access::READ_ONLY;
        Ops\GraphicsOps::initGraphics($this);
    }

    // ------------------------------------------------------------------ running

    /**
     * Runs PostScript source to the end (or until an uncaught error / quit / limit).
     * Returns true on success; on failure $this->failure describes the error.
     */
    public function run(string $source, string $name = '%stdin'): bool
    {
        $file = PsFile::fromString($source, $name);
        $file->reusable = false;
        $this->e[] = new FileFrame($file);
        try {
            $this->runUntil(0);
        } catch (Signal $s) {
            if ($s->kind !== Signal::QUIT) {
                $this->failure ??= ['error' => $s->kind, 'command' => $s->getMessage(), 'offset' => $file->pos];
            }
            $this->e = [];
        } catch (\Throwable $t) {
            // An interpreter defect must not take the host application down: report it as a failure.
            $this->failure = ['error' => 'internal', 'command' => get_class($t) . ': ' . $t->getMessage() . ' at '
                . basename($t->getFile()) . ':' . $t->getLine(), 'offset' => $file->pos];
            $this->e = [];
        }
        if ($this->failure !== null && $this->failure['offset'] === null) {
            $this->failure['offset'] = $file->pos;
        }

        return $this->failure === null;
    }

    /** Executes the loop until the execution stack shrinks to $depth entries. */
    public function runUntil(int $depth): void
    {
        $maxOps = $this->limits->operations;
        while (($n = count($this->e)) > $depth) {
            if ((++$this->opCount & 0x3FFF) === 0) {
                $this->checkLimits();
            }
            if ($this->opCount > $maxOps) {
                throw new Signal(Signal::LIMIT, 'operation limit reached');
            }
            $f = $this->e[$n - 1];
            if ($f instanceof ProcFrame) {
                $obj = $f->buf->items[$f->off + $f->pc];
                if (++$f->pc >= $f->len) {
                    array_pop($this->e); // tail call: frees the slot before executing the last element
                }
            } elseif ($f instanceof FileFrame) {
                try {
                    $obj = Scanner::next($this, $f->file);
                } catch (PsError $err) {
                    $this->signalError($err->errorName, $f->file);
                    continue;
                }
                if ($obj === Scanner::eof()) {
                    array_pop($this->e);
                    continue;
                }
            } elseif ($f instanceof LoopFrame) {
                try {
                    $this->stepLoop($f, $n);
                } catch (PsError $err) {
                    $this->signalError($err->errorName, $f->proc);
                }
                continue;
            } else {
                if ($f instanceof StoppedFrame) {
                    array_pop($this->e);
                    $this->o[] = false;
                } elseif ($f instanceof CallbackFrame) {
                    array_pop($this->e);
                    ($f->fn)();
                } else {
                    // A barrier below $depth is never reached here; anything else is a bug.
                    throw new \LogicException('Unexpected execution stack entry ' . get_class($f));
                }
                continue;
            }

            // Execute one object taken from a procedure or scanned from a file.
            if ($obj instanceof PsName) {
                if ($obj->exec) {
                    try {
                        $this->execName($obj);
                    } catch (PsError $err) {
                        $this->signalError($err->errorName, $obj);
                    }
                } else {
                    $this->o[] = $obj;
                }
            } elseif ($obj instanceof PsOperator && $obj->exec) {
                $this->callOperator($obj);
            } elseif (($obj instanceof PsString || $obj instanceof PsFile) && $obj->exec) {
                try {
                    $this->execValue($obj);
                } catch (PsError $err) {
                    $this->signalError($err->errorName, $obj);
                }
            } else {
                $this->o[] = $obj; // literals and nested procedures are pushed
            }
        }
    }

    private function stepLoop(LoopFrame $f, int $n): void
    {
        switch ($f->kind) {
            case LoopFrame::REPEAT:
                if ($f->i <= 0) {
                    array_pop($this->e);

                    return;
                }
                $f->i--;
                break;
            case LoopFrame::LOOP:
                break;
            case LoopFrame::FOR:
                $cur = $f->a;
                if ($f->b >= 0 ? $cur > $f->c : $cur < $f->c) {
                    array_pop($this->e);

                    return;
                }
                $this->o[] = $cur;
                $f->a = $cur + $f->b;
                break;
            case LoopFrame::FORALL_ARRAY:
                if ($f->i >= $f->a->len) {
                    array_pop($this->e);

                    return;
                }
                $this->o[] = $f->a->buf->items[$f->a->off + $f->i++];
                break;
            case LoopFrame::FORALL_STRING:
                if ($f->i >= $f->a->len) {
                    array_pop($this->e);

                    return;
                }
                $this->o[] = $f->a->byteAt($f->i++);
                break;
            case LoopFrame::FORALL_DICT:
                /** @var list<string> $keys */
                $keys = $f->b;
                while ($f->i < count($keys) && !array_key_exists($keys[$f->i], $f->a->vals)) {
                    $f->i++; // entry removed during forall
                }
                if ($f->i >= count($keys)) {
                    array_pop($this->e);

                    return;
                }
                $k = $keys[$f->i++];
                $this->o[] = $this->keyObject($f->a, $k);
                $this->o[] = $f->a->vals[$k];
                break;
            case LoopFrame::FORALL_LIST:
                // a: list of [arguments, procedure index]; b: procedures (or null to use proc)
                if ($f->i >= count($f->a)) {
                    array_pop($this->e);

                    return;
                }
                [$args, $which] = $f->a[$f->i++];
                foreach ($args as $v) {
                    $this->o[] = $v;
                }
                $this->execValue($f->b === null ? $f->proc : $f->b[$which]);

                return;
        }
        $this->execValue($f->proc);
    }

    public function execName(PsName $name): void
    {
        $key = $name->name;
        for ($i = count($this->d) - 1; $i >= 0; $i--) {
            $v = $this->d[$i]->vals[$key] ?? null;
            if ($v !== null) {
                if ($v instanceof PsOperator && $v->exec) {
                    $this->callOperator($v);
                } elseif ($v instanceof PsArray) {
                    if ($v->exec) {
                        if ($v->len > 0) {
                            $this->pushFrame(new ProcFrame($v->buf, $v->off, $v->len));
                        }
                    } else {
                        $this->o[] = $v;
                    }
                } else {
                    $this->execValue($v);
                }

                return;
            }
        }
        $this->signalError('undefined', $name);
    }

    /** Executes an object as exec would: procedures run, names are looked up, literals are pushed. */
    public function execValue(mixed $v): void
    {
        if ($v instanceof PsOperator) {
            if ($v->exec) {
                $this->callOperator($v);
            } else {
                $this->o[] = $v;
            }
        } elseif ($v instanceof PsArray) {
            if ($v->exec) {
                if ($v->len > 0) {
                    $this->pushFrame(new ProcFrame($v->buf, $v->off, $v->len));
                }
            } else {
                $this->o[] = $v;
            }
        } elseif ($v instanceof PsName) {
            if ($v->exec) {
                $this->execName($v);
            } else {
                $this->o[] = $v;
            }
        } elseif ($v instanceof PsString && $v->exec) {
            $this->pushFrame(new FileFrame(PsFile::fromString($v->value(), '%string')));
        } elseif ($v instanceof PsFile && $v->exec) {
            $this->pushFrame(new FileFrame($v));
        } else {
            $this->o[] = $v;
        }
    }

    public function pushFrame(object $frame): void
    {
        if (count($this->e) >= $this->limits->execStack) {
            throw new PsError('execstackoverflow');
        }
        $this->e[] = $frame;
    }

    private function callOperator(PsOperator $op): void
    {
        $this->popped = [];
        $base = count($this->o);
        try {
            ($op->fn)();
        } catch (PsError $err) {
            $this->restoreOperands($base);
            $this->signalError($err->errorName, $op);
        } catch (Signal $s) {
            if ($s->kind !== Signal::STOP) {
                throw $s;
            }
            $this->doStop(); // a stop that crossed a nested call continues here
        }
    }

    private function restoreOperands(int $base): void
    {
        $keep = $base - count($this->popped);
        while (count($this->o) > $keep) {
            array_pop($this->o);
        }
        for ($i = count($this->popped) - 1; $i >= 0; $i--) {
            $this->o[] = $this->popped[$i];
        }
        $this->popped = [];
    }

    /**
     * Raises a PostScript error: pushes the offending object and executes errordict's handler.
     */
    public function signalError(string $name, mixed $culprit): void
    {
        if ($this->traceErrors && count($this->errorLog) < 200) {
            $this->errorLog[] = $name . ' ' . Format::brief($culprit) . ' | ' . implode(' ', array_map([Format::class, 'brief'], array_slice($this->o, -4)));
        }
        if (count($this->o) >= $this->limits->operandStack) {
            $this->o = array_slice($this->o, 0, $this->limits->operandStack - 1);
        }
        $this->o[] = $culprit;
        $handler = $this->errordict->vals[$name] ?? null;
        if ($handler === null) {
            $this->fail($name, $culprit);
        }
        $this->execValue($handler);
    }

    /** Records the error in $error (default errordict handlers). */
    public function recordError(string $name, mixed $culprit): void
    {
        $e = $this->dollarError;
        $e->vals['newerror'] = true;
        $e->vals['errorname'] = PsName::lit($name);
        $e->vals['command'] = $culprit;
        $e->vals['errorinfo'] = PsNull::get();
    }

    /** stop: unwinds to the nearest stopped context, or ends the job. */
    public function doStop(): void
    {
        for ($i = count($this->e) - 1; $i >= 0; $i--) {
            $f = $this->e[$i];
            if ($f instanceof StoppedFrame) {
                $this->unwindTo($i);
                $this->o[] = true;

                return;
            }
            if ($f instanceof BarrierFrame) {
                $this->unwindTo($i + 1);
                throw new Signal(Signal::STOP);
            }
        }
        $this->unwindTo(0);
        $err = $this->dollarError->vals['errorname'] ?? null;
        $cmd = $this->dollarError->vals['command'] ?? null;
        $this->fail($err instanceof PsName ? $err->name : 'stop', $cmd);
    }

    /** Pops execution frames down to (but not including) index $i, running callbacks. */
    private function unwindTo(int $i): void
    {
        while (count($this->e) > $i) {
            $f = array_pop($this->e);
            if ($f instanceof CallbackFrame) {
                ($f->fn)();
            }
        }
    }

    /** exit: leaves the innermost loop. */
    public function doExit(): void
    {
        for ($i = count($this->e) - 1; $i >= 0; $i--) {
            $f = $this->e[$i];
            if ($f instanceof LoopFrame) {
                $this->unwindTo($i);

                return;
            }
            if ($f instanceof StoppedFrame || $f instanceof BarrierFrame || $f instanceof FileFrame) {
                throw new PsError('invalidexit');
            }
        }
        throw new PsError('invalidexit');
    }

    /** @return never */
    private function fail(string $error, mixed $culprit): void
    {
        $this->failure = ['error' => $error, 'command' => Format::brief($culprit), 'offset' => null];
        throw new Signal(Signal::FATAL, $error);
    }

    /**
     * Runs a procedure (or any executable object) to completion from PHP code and returns.
     * A stop inside it that is not caught there propagates to the caller's stopped context.
     */
    public function callProc(mixed $proc): void
    {
        // Each call runs a nested execution loop in PHP: a glyph procedure showing text in its own font,
        // or a tint transform calling itself, must end with a PostScript error, not exhaust PHP's stack.
        if ($this->callDepth >= self::MAX_CALL_DEPTH) {
            throw new PsError('limitcheck', 'procedures run by operators nested too deeply');
        }
        $this->callDepth++;
        try {
            $this->callProcInner($proc);
        } finally {
            $this->callDepth--;
        }
    }

    private function callProcInner(mixed $proc): void
    {
        $saved = $this->popped;
        $this->e[] = new BarrierFrame();
        $depth = count($this->e);
        try {
            $this->execValue($proc);
            $this->runUntil($depth);
        } finally {
            // drop anything above and including the barrier (normal return leaves only the barrier)
            while (count($this->e) >= $depth) {
                array_pop($this->e);
            }
            $this->popped = $saved;
        }
    }

    private function checkLimits(): void
    {
        if (microtime(true) > $this->deadline) {
            throw new Signal(Signal::LIMIT, 'time limit reached');
        }
        if (memory_get_usage() > $this->limits->memoryBytes) {
            throw new Signal(Signal::LIMIT, 'memory limit reached');
        }
    }

    /** The file currently being executed (for currentfile). */
    public function currentFile(): ?PsFile
    {
        for ($i = count($this->e) - 1; $i >= 0; $i--) {
            if ($this->e[$i] instanceof FileFrame) {
                return $this->e[$i]->file;
            }
        }

        return null;
    }

    public function stdout(): PsFile
    {
        return $this->stdout;
    }

    // ------------------------------------------------------------------ operand stack helpers

    public function op(string $name, \Closure $fn, ?PsDict $dict = null): PsOperator
    {
        $op = new PsOperator($name, $fn);
        $target = $dict ?? $this->systemdict;
        $target->vals[$name] = $op;

        return $op;
    }

    public function push(mixed $v): void
    {
        if (count($this->o) >= $this->limits->operandStack) {
            throw new PsError('stackoverflow');
        }
        $this->o[] = $v;
    }

    public function pop(): mixed
    {
        if ($this->o === []) {
            throw new PsError('stackunderflow');
        }
        $v = array_pop($this->o);
        $this->popped[] = $v;

        return $v;
    }

    public function peek(int $depth = 0): mixed
    {
        $n = count($this->o);
        if ($depth >= $n) {
            throw new PsError('stackunderflow');
        }

        return $this->o[$n - 1 - $depth];
    }

    public function popInt(): int
    {
        $v = $this->pop();
        if (!is_int($v)) {
            throw new PsError('typecheck');
        }

        return $v;
    }

    public function popNum(): int|float
    {
        $v = $this->pop();
        if (!is_int($v) && !is_float($v)) {
            throw new PsError('typecheck');
        }

        return $v;
    }

    public function popFloat(): float
    {
        return (float) $this->popNum();
    }

    public function popBool(): bool
    {
        $v = $this->pop();
        if (!is_bool($v)) {
            throw new PsError('typecheck');
        }

        return $v;
    }

    public function popString(): PsString
    {
        $v = $this->pop();
        if (!$v instanceof PsString) {
            throw new PsError('typecheck');
        }

        return $v;
    }

    public function popArray(): PsArray
    {
        $v = $this->pop();
        if (!$v instanceof PsArray) {
            throw new PsError('typecheck');
        }

        return $v;
    }

    /** A procedure operand (any array; PostScript only requires it to be executable when run). */
    public function popProc(): PsArray
    {
        $v = $this->pop();
        if (!$v instanceof PsArray) {
            throw new PsError('typecheck');
        }

        return $v;
    }

    public function popDict(): PsDict
    {
        $v = $this->pop();
        if (!$v instanceof PsDict) {
            throw new PsError('typecheck');
        }

        return $v;
    }

    public function popFile(): PsFile
    {
        $v = $this->pop();
        if (!$v instanceof PsFile) {
            throw new PsError('typecheck');
        }

        return $v;
    }

    /** A name or string operand, as text. */
    public function popNameText(): string
    {
        $v = $this->pop();
        if ($v instanceof PsName) {
            return $v->name;
        }
        if ($v instanceof PsString) {
            return $v->value();
        }
        throw new PsError('typecheck');
    }

    /** @return array{float, float, float, float, float, float} */
    public function popMatrix(): array
    {
        return $this->matrixValues($this->popArray());
    }

    /** @return array{float, float, float, float, float, float} */
    public function matrixValues(PsArray $a): array
    {
        if ($a->len !== 6) {
            throw new PsError('rangecheck');
        }
        $m = [];
        foreach ($a->items() as $v) {
            if (!is_int($v) && !is_float($v)) {
                throw new PsError('typecheck');
            }
            $m[] = (float) $v;
        }

        return $m;
    }

    public function clearToMark(): void
    {
        $n = $this->countToMark();
        array_splice($this->o, count($this->o) - $n - 1);
    }

    public function countToMark(): int
    {
        for ($i = count($this->o) - 1, $n = 0; $i >= 0; $i--, $n++) {
            if ($this->o[$i] instanceof PsMark) {
                return $n;
            }
        }
        throw new PsError('unmatchedmark');
    }

    // ------------------------------------------------------------------ object construction

    public function newDict(int $maxLength = 0): PsDict
    {
        if ($maxLength < 0) {
            throw new PsError('rangecheck');
        }

        return new PsDict($maxLength, $this->global, $this->saveLevel);
    }

    /** @param list<mixed> $items */
    public function newArray(array $items, bool $exec = false): PsArray
    {
        return new PsArray(new ArrBuf($items, $this->global, $this->saveLevel), 0, count($items), $exec);
    }

    /** @param list<mixed> $items */
    public function newProc(array $items): PsArray
    {
        $a = new PsArray(new ArrBuf($items, $this->global, $this->saveLevel), 0, count($items), true);
        if ($this->packing) {
            $a->packed = true;
            $a->access = Access::READ_ONLY;
        }

        return $a;
    }

    public function newString(string $s): PsString
    {
        if (strlen($s) > $this->limits->stringLength) {
            throw new PsError('limitcheck');
        }

        return new PsString(new StrBuf($s), 0, strlen($s), false, Access::UNLIMITED, $this->global);
    }

    // ------------------------------------------------------------------ dictionaries

    /** Encodes a dictionary key (PLRM: strings are converted to names; equal numbers are equal keys). */
    public static function key(mixed $k): string
    {
        if ($k instanceof PsName) {
            return $k->name;
        }
        if ($k instanceof PsString) {
            return $k->value();
        }
        if (is_int($k)) {
            return "\0i" . $k;
        }
        if (is_float($k)) {
            return floor($k) === $k && abs($k) < 2147483648.0 ? "\0i" . (int) $k : "\0r" . $k;
        }
        if (is_bool($k)) {
            return $k ? "\0t" : "\0f";
        }
        if ($k instanceof PsNull) {
            throw new PsError('typecheck');
        }
        if ($k instanceof PsArray) {
            return "\0a" . spl_object_id($k->buf) . ':' . $k->off . ':' . $k->len;
        }

        return "\0o" . spl_object_id($k);
    }

    public function keyObject(PsDict $d, string $k): mixed
    {
        return $d->keyObjs[$k] ?? PsName::lit($k);
    }

    public function dictGet(PsDict $d, mixed $key): mixed
    {
        return $d->vals[self::key($key)] ?? null;
    }

    public function dictPut(PsDict $d, mixed $key, mixed $value): void
    {
        if ($d->access < Access::UNLIMITED) {
            throw new PsError('invalidaccess');
        }
        $k = self::key($key);
        $this->journalDict($d);
        if ($k !== '' && $k[0] === "\0" && !isset($d->vals[$k])) {
            $d->keyObjs[$k] = $key;
        }
        if (!isset($d->vals[$k]) && count($d->vals) >= $this->limits->dictLength) {
            throw new PsError('dictfull');
        }
        $d->vals[$k] = $value;
        if (count($d->vals) > $d->maxLength) {
            $d->maxLength = count($d->vals);
        }
    }

    public function dictUndef(PsDict $d, mixed $key): void
    {
        if ($d->access < Access::UNLIMITED) {
            throw new PsError('invalidaccess');
        }
        $k = self::key($key);
        if (array_key_exists($k, $d->vals)) {
            $this->journalDict($d);
            unset($d->vals[$k], $d->keyObjs[$k]);
        }
    }

    /** Looks a name up in the dictionary stack; null when undefined. */
    public function lookup(string $key): mixed
    {
        for ($i = count($this->d) - 1; $i >= 0; $i--) {
            $v = $this->d[$i]->vals[$key] ?? null;
            if ($v !== null) {
                return $v;
            }
        }

        return null;
    }

    public function where(string $key): ?PsDict
    {
        for ($i = count($this->d) - 1; $i >= 0; $i--) {
            if (isset($this->d[$i]->vals[$key])) {
                return $this->d[$i];
            }
        }

        return null;
    }

    public function currentDict(): PsDict
    {
        return $this->d[count($this->d) - 1];
    }

    // ------------------------------------------------------------------ arrays

    public function arrayPut(PsArray $a, int $i, mixed $v): void
    {
        if ($a->access < Access::UNLIMITED) {
            throw new PsError('invalidaccess');
        }
        if ($i < 0 || $i >= $a->len) {
            throw new PsError('rangecheck');
        }
        $this->journalArray($a->buf);
        $a->buf->items[$a->off + $i] = $v;
    }

    /** @param list<mixed> $values */
    public function arrayPutInterval(PsArray $a, int $i, array $values): void
    {
        if ($a->access < Access::UNLIMITED) {
            throw new PsError('invalidaccess');
        }
        if ($i < 0 || $i + count($values) > $a->len) {
            throw new PsError('rangecheck');
        }
        $this->journalArray($a->buf);
        foreach ($values as $k => $v) {
            $a->buf->items[$a->off + $i + $k] = $v;
        }
    }

    // ------------------------------------------------------------------ save / restore

    private function journalDict(PsDict $d): void
    {
        if ($this->saveLevel > 0 && !$d->global && $d->level < $this->saveLevel && $d->journaled < $this->saveLevel) {
            $this->journal[$this->saveLevel][] = [$d, $d->vals, $d->keyObjs, $d->journaled];
            $d->journaled = $this->saveLevel;
        }
    }

    private function journalArray(ArrBuf $b): void
    {
        if ($this->saveLevel > 0 && !$b->global && $b->level < $this->saveLevel && $b->journaled < $this->saveLevel) {
            $this->journal[$this->saveLevel][] = [$b, $b->items, null, $b->journaled];
            $b->journaled = $this->saveLevel;
        }
    }

    public function save(): PsSave
    {
        if (count($this->saves) >= $this->limits->saveDepth) {
            throw new PsError('limitcheck');
        }
        $s = new PsSave($this->saveLevel + 1, $this->gs->copy(), $this->gstack, $this->global);
        $this->saveLevel++;
        $this->journal[$this->saveLevel] = [];
        $this->saves[] = $s;
        // save performs an implicit gsave
        $this->gs->fromSave = true;
        $this->gstack[] = $this->gs;
        $this->gs = $this->gs->copy();

        return $s;
    }

    public function restore(PsSave $s): void
    {
        if (!$s->valid || $s->level > $this->saveLevel) {
            throw new PsError('invalidrestore');
        }
        for ($lvl = $this->saveLevel; $lvl >= $s->level; $lvl--) {
            foreach (array_reverse($this->journal[$lvl] ?? []) as [$obj, $vals, $keyObjs, $journaled]) {
                if ($obj instanceof PsDict) {
                    $obj->vals = $vals;
                    $obj->keyObjs = $keyObjs;
                } else {
                    $obj->items = $vals;
                }
                $obj->journaled = $journaled;
            }
            unset($this->journal[$lvl]);
        }
        while ($this->saves !== [] && end($this->saves)->level >= $s->level) {
            array_pop($this->saves)->valid = false;
        }
        $this->saveLevel = $s->level - 1;
        $this->gs = $s->gs->copy();
        $this->gstack = $s->gstack;
        $this->global = $s->global;
        // forget dictionaries created after the save that are still on the dictionary stack
        while (count($this->d) > 3 && end($this->d)->level >= $s->level && !end($this->d)->global) {
            array_pop($this->d);
        }
    }
}
