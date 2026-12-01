<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * A PostScript array or packed array: a window (offset, length) on a shared buffer.
 * An executable array is a procedure.
 */
final class PsArray
{
    public function __construct(
        public ArrBuf $buf,
        public int $off,
        public int $len,
        public bool $exec = false,
        public int $access = Access::UNLIMITED,
        public bool $packed = false,
    ) {
    }

    /** @return list<mixed> */
    public function items(): array
    {
        return $this->off === 0 && $this->len === count($this->buf->items)
            ? $this->buf->items
            : array_slice($this->buf->items, $this->off, $this->len);
    }

    public function get(int $i): mixed
    {
        return $this->buf->items[$this->off + $i];
    }

    public function sub(int $off, int $len): self
    {
        return new self($this->buf, $this->off + $off, $len, $this->exec, $this->access, $this->packed);
    }

    public function with(bool $exec): self
    {
        return new self($this->buf, $this->off, $this->len, $exec, $this->access, $this->packed);
    }
}
