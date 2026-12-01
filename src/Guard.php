<?php

declare(strict_types=1);

namespace Epskit;

/**
 * Keeps failures inside epskit from taking the host application down.
 *
 * Everything run through Guard::run() either returns or throws an EpskitException (a RuntimeException,
 * so `catch (Exception $e)` catches it): other exceptions and PHP errors (TypeError, ValueError, stack
 * overflow detected by PHP…) are wrapped in one. PHP warnings and notices raised inside are collected
 * instead of reaching the application's error handler (which might turn them into exceptions or stop the
 * request). What PHP cannot report as an exception (memory_limit, max_execution_time) is avoided by limits
 * derived from php.ini (see PostScript\Limits) and size checks before large allocations.
 */
final class Guard
{
    /**
     * @template T
     * @param callable(): T $fn
     * @param list<string>|null $notices receives the warnings and notices raised inside (at most 20)
     * @return T
     */
    public static function run(callable $fn, ?array &$notices = null): mixed
    {
        $notices = [];
        set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0) use (&$notices): bool {
            if ((error_reporting() & $level) !== 0 && count($notices) < 20) {
                $notices[] = $message . ' (' . basename($file) . ':' . $line . ')';
            }

            return true; // handled: never reaches the application's handler
        });
        try {
            return $fn();
        } catch (EpskitException $e) {
            throw $e;
        } catch (\Throwable $t) {
            throw new EpskitException('internal error: ' . get_class($t) . ': ' . $t->getMessage() . ' (' . basename($t->getFile())
                . ':' . $t->getLine() . ')', 0, $t);
        } finally {
            restore_error_handler();
        }
    }
}
