<?php

declare(strict_types=1);

namespace Epskit\Tests;

/**
 * Minimal assertion helpers so the test suite runs with plain PHP (no PHPUnit needed).
 */
abstract class TestCase
{
    public int $assertions = 0;

    protected function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        $this->assertions++;
        if ($expected !== $actual) {
            throw new AssertionFailed(($message !== '' ? $message . ': ' : '') . 'expected ' . self::show($expected) . ', got ' . self::show($actual));
        }
    }

    protected function assertTrue(bool $condition, string $message = 'condition is false'): void
    {
        $this->assertions++;
        if (!$condition) {
            throw new AssertionFailed($message);
        }
    }

    protected function assertNull(mixed $actual, string $message = ''): void
    {
        $this->assertSame(null, $actual, $message);
    }

    /** @param class-string<\Throwable> $class */
    protected function assertThrows(string $class, callable $fn, string $messagePart = ''): void
    {
        $this->assertions++;
        try {
            $fn();
        } catch (\Throwable $e) {
            if (!$e instanceof $class) {
                throw new AssertionFailed('expected ' . $class . ', got ' . get_class($e) . ': ' . $e->getMessage());
            }
            if ($messagePart !== '' && !str_contains($e->getMessage(), $messagePart)) {
                throw new AssertionFailed('exception message "' . $e->getMessage() . '" does not contain "' . $messagePart . '"');
            }

            return;
        }
        throw new AssertionFailed('expected ' . $class . ' to be thrown');
    }

    protected function skip(string $reason): void
    {
        throw new Skipped($reason);
    }

    protected function requireGd(): void
    {
        if (!function_exists('imagecreatefromstring')) {
            $this->skip('GD extension not loaded');
        }
    }

    /** Decodes a PNG with GD and returns [width, height, rgba at (x, y)]. @return array{int, int, list<int>} */
    protected function pngPixel(string $png, int $x, int $y): array
    {
        $im = imagecreatefromstring($png);
        $this->assertTrue($im !== false, 'PNG decodes with GD');
        if (!imageistruecolor($im)) {
            imagepalettetotruecolor($im);
        }
        $c = imagecolorat($im, $x, $y);
        $rgba = [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF, ($c >> 24) & 0x7F];

        return [imagesx($im), imagesy($im), $rgba];
    }

    private static function show(mixed $v): string
    {
        if (is_string($v)) {
            return strlen($v) > 60 || preg_match('/[^\x20-\x7E]/', $v) === 1
                ? 'bytes(' . strlen($v) . ') ' . bin2hex(substr($v, 0, 24)) . (strlen($v) > 24 ? '…' : '')
                : '"' . $v . '"';
        }

        return var_export($v, true);
    }
}

final class AssertionFailed extends \Exception
{
}

final class Skipped extends \Exception
{
}
