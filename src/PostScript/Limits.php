<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * Resource limits that protect the host from hostile or broken input.
 *
 * The time and memory limits default to what php.ini leaves: PHP stops a script that exceeds
 * memory_limit or max_execution_time with a fatal error that cannot be caught, so epskit must stop first
 * and report the failure instead.
 */
final class Limits
{
    /** Seconds of the PHP time limit kept free for the caller after epskit returns. */
    private const TIME_MARGIN = 3.0;

    public readonly float $seconds;
    public readonly int $memoryBytes;

    /**
     * @param float|null $seconds null: 30 s, or less when max_execution_time leaves less
     * @param int|null $memoryBytes null: 512 MB, or 70 % of what memory_limit leaves when that is less
     */
    public function __construct(
        public readonly int $operations = 50_000_000,
        ?float $seconds = null,
        ?int $memoryBytes = null,
        public readonly int $operandStack = 100_000,
        public readonly int $dictStack = 1_000,
        public readonly int $execStack = 10_000,
        public readonly int $stringLength = 16 * 1024 * 1024,
        public readonly int $arrayLength = 1_000_000,
        public readonly int $dictLength = 1_000_000,
        public readonly int $saveDepth = 100,
    ) {
        $left = self::secondsLeft();
        $this->seconds = $seconds ?? max(1.0, min(30.0, $left === null ? 30.0 : $left - self::TIME_MARGIN));
        $mem = self::memoryLeft();
        $this->memoryBytes = $memoryBytes ?? (int) max(16 * 1024 * 1024, min(512 * 1024 * 1024,
            $mem === null ? 512 * 1024 * 1024 : memory_get_usage() + 0.7 * $mem));
    }

    /** Seconds left before max_execution_time stops the script; null when there is no limit. */
    public static function secondsLeft(): ?float
    {
        $max = (int) ini_get('max_execution_time');
        if ($max <= 0) {
            return null;
        }
        $start = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));

        return $max - (microtime(true) - $start);
    }

    /** Bytes left below memory_limit; null when there is no limit. */
    public static function memoryLeft(): ?int
    {
        $limit = self::bytes((string) ini_get('memory_limit'));

        return $limit < 0 ? null : max(0, $limit - memory_get_usage());
    }

    /**
     * Throws an EpskitException when $bytes more would exceed memory_limit: PHP would otherwise stop the
     * script with a fatal error that cannot be caught.
     */
    public static function ensureMemory(int $bytes, string $what): void
    {
        $left = self::memoryLeft();
        if ($left !== null && $bytes > $left * 0.9) {
            throw new \Epskit\EpskitException(sprintf('%s needs about %d MB, more than memory_limit leaves (%d MB)',
                $what, intdiv($bytes, 1 << 20) + 1, intdiv($left, 1 << 20)));
        }
    }

    /** A php.ini size ("128M", "1G", "-1") in bytes; -1 for no limit. */
    public static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $n = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $n * 1024 ** 3,
            'm' => $n * 1024 ** 2,
            'k' => $n * 1024,
            default => $n,
        };
    }
}
