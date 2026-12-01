<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * A PostScript string object: a window (offset, length) on a shared byte buffer. Strings are mutable and
 * are not restored by restore (PLRM 3.7.3).
 */
final class PsString
{
    public function __construct(
        public StrBuf $buf,
        public int $off,
        public int $len,
        public bool $exec = false,
        public int $access = Access::UNLIMITED,
        public bool $global = false,
    ) {
    }

    public static function of(string $value, bool $global = false): self
    {
        return new self(new StrBuf($value), 0, strlen($value), false, Access::UNLIMITED, $global);
    }

    public function value(): string
    {
        return $this->off === 0 && $this->len === strlen($this->buf->data)
            ? $this->buf->data
            : substr($this->buf->data, $this->off, $this->len);
    }

    public function byteAt(int $i): int
    {
        return ord($this->buf->data[$this->off + $i]);
    }

    public function setByte(int $i, int $byte): void
    {
        $this->buf->data[$this->off + $i] = chr($byte);
    }

    /** Overwrites bytes starting at $i (the caller checks the range). */
    public function write(int $i, string $bytes): void
    {
        if ($bytes !== '') {
            $this->buf->data = substr_replace($this->buf->data, $bytes, $this->off + $i, strlen($bytes));
        }
    }

    public function sub(int $off, int $len): self
    {
        return new self($this->buf, $this->off + $off, $len, $this->exec, $this->access, $this->global);
    }

    public function with(bool $exec): self
    {
        return new self($this->buf, $this->off, $this->len, $exec, $this->access, $this->global);
    }
}
