<?php

declare(strict_types=1);

namespace Epskit\Pdf;

/**
 * Minimal PDF file writer (PDF 1.7, ISO 32000-1): numbered objects, Flate-compressed streams,
 * a classic cross-reference table and trailer.
 */
final class PdfWriter
{
    /** @var array<int, string|null> object bodies (null while reserved) */
    private array $objects = [];

    /** Reserves an object number to be filled later with set(). */
    public function reserve(): int
    {
        $this->objects[] = null;

        return count($this->objects);
    }

    public function set(int $id, string $body): void
    {
        $this->objects[$id - 1] = $body;
    }

    public function add(string $body): int
    {
        $this->objects[] = $body;

        return count($this->objects);
    }

    /** Adds a stream object; $dict holds the extra dictionary entries (without << >>). */
    public function addStream(string $data, string $dict = '', bool $compress = true): int
    {
        return $this->add(self::stream($data, $dict, $compress));
    }

    public static function stream(string $data, string $dict = '', bool $compress = true): string
    {
        if ($compress && strlen($data) > 64) {
            $data = (string) gzcompress($data, 6);
            $dict = trim('/Filter /FlateDecode ' . $dict);
        }

        return '<< ' . trim($dict . ' /Length ' . strlen($data)) . " >>\nstream\n" . $data . "\nendstream";
    }

    /** The complete file. */
    public function output(int $rootId, ?int $infoId = null): string
    {
        $out = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($this->objects as $i => $body) {
            $offsets[$i + 1] = strlen($out);
            $out .= ($i + 1) . " 0 obj\n" . ($body ?? 'null') . "\nendobj\n";
        }
        $xref = strlen($out);
        $n = count($this->objects) + 1;
        $out .= "xref\n0 $n\n0000000000 65535 f \n";
        for ($i = 1; $i < $n; $i++) {
            $out .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $out .= "trailer\n<< /Size $n /Root $rootId 0 R" . ($infoId !== null ? " /Info $infoId 0 R" : '') . " >>\nstartxref\n$xref\n%%EOF\n";

        return $out;
    }

    /** A number with at most $decimals decimals and no exponent. */
    public static function num(float|int $v, int $decimals = 4): string
    {
        if (is_int($v)) {
            return (string) $v;
        }
        if (!is_finite($v)) {
            return '0';
        }
        $s = rtrim(rtrim(number_format($v, $decimals, '.', ''), '0'), '.');

        return $s === '-0' || $s === '' ? '0' : $s;
    }

    /** A PDF name object: /Name with # escapes for delimiters and non-regular characters. */
    public static function name(string $n): string
    {
        $out = '/';
        $len = strlen($n);
        for ($i = 0; $i < $len; $i++) {
            $c = $n[$i];
            $o = ord($c);
            $out .= ($o < 33 || $o > 126 || str_contains('#()<>[]{}/%', $c)) ? sprintf('#%02X', $o) : $c;
        }

        return $out;
    }

    /** A PDF literal string. */
    public static function str(string $s): string
    {
        return '(' . strtr($s, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '\\r']) . ')';
    }
}
