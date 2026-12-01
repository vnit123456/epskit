<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * A PostScript name object. Instances are interned: there is one literal and one executable
 * instance per name text, so names can be compared with ===.
 */
final class PsName
{
    /** @var array<string, PsName> */
    private static array $literal = [];
    /** @var array<string, PsName> */
    private static array $executable = [];

    private function __construct(
        public readonly string $name,
        public readonly bool $exec,
    ) {
    }

    public static function lit(string $name): self
    {
        return self::$literal[$name] ??= new self($name, false);
    }

    public static function exe(string $name): self
    {
        return self::$executable[$name] ??= new self($name, true);
    }

    public function withExec(bool $exec): self
    {
        return $exec ? self::exe($this->name) : self::lit($this->name);
    }
}
