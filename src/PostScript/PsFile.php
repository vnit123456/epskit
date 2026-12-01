<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * A PostScript file object. Readable files hold their bytes in memory ($data, read position $pos);
 * decoding filters fill $data lazily on first access (the source is consumed up to the filter's EOD).
 * Writable files (%stdout, %stderr and encoding filters on them) append to the interpreter's output log.
 *
 * No file of the host file system can ever be opened: there is no constructor for that.
 */
final class PsFile
{
    public string $data = '';
    public int $pos = 0;
    public bool $closed = false;
    public bool $exec = false;
    /** Raw JPEG bytes when this is a DCTDecode filter (decoded pixels are never produced). */
    public ?string $jpeg = null;
    /** True for ReusableStreamDecode and in-memory sources that support setfileposition. */
    public bool $reusable = false;

    /**
     * @param \Closure(): string|null $fill produces the whole content on first read
     * @param \Closure(PsFile): void|null $onClose called once by closefile / at EOD for eexec
     * @param \Closure(string): void|null $sink receives written bytes (writable files)
     */
    public function __construct(
        public readonly string $name,
        private ?\Closure $fill = null,
        public ?\Closure $onClose = null,
        public readonly ?\Closure $sink = null,
    ) {
    }

    public static function fromString(string $data, string $name = '%string'): self
    {
        $f = new self($name);
        $f->data = $data;
        $f->reusable = true;

        return $f;
    }

    public function isWritable(): bool
    {
        return $this->sink !== null;
    }

    /** Runs the lazy filler, if any. */
    public function ensure(): void
    {
        if ($this->fill !== null) {
            $fill = $this->fill;
            $this->fill = null;
            $this->data = $fill();
        }
    }

    public function read(int $n): string
    {
        $this->ensure();
        if ($this->closed || $n <= 0) {
            return '';
        }
        $s = (string) substr($this->data, $this->pos, $n);
        $this->pos += strlen($s);

        return $s;
    }

    /** Next byte, or -1 at end of file. */
    public function readByte(): int
    {
        $this->ensure();
        if ($this->closed || $this->pos >= strlen($this->data)) {
            return -1;
        }

        return ord($this->data[$this->pos++]);
    }

    public function available(): int
    {
        $this->ensure();

        return $this->closed ? -1 : strlen($this->data) - $this->pos;
    }

    public function write(string $bytes): void
    {
        if ($this->sink === null) {
            throw new PsError('ioerror', 'file is not writable');
        }
        ($this->sink)($bytes);
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        if ($this->onClose !== null) {
            $cb = $this->onClose;
            $this->onClose = null;
            $cb($this);
        }
    }
}
