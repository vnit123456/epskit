<?php

declare(strict_types=1);

/**
 * Test runner: php tests/run.php [filter]
 * Runs every public method named test* in tests/*Test.php.
 */

use Epskit\Tests\AssertionFailed;
use Epskit\Tests\Skipped;
use Epskit\Tests\TestCase;

require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/TestCase.php';

error_reporting(E_ALL);
set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
    if ((error_reporting() & $no) === 0) {
        return false; // silenced with @
    }
    throw new \ErrorException($str, 0, $no, $file, $line);
});

$filter = $argv[1] ?? '';
$passed = $failed = $skipped = $assertions = 0;
$start = microtime(true);
foreach (glob(__DIR__ . '/*Test.php') ?: [] as $file) {
    require_once $file;
    $class = 'Epskit\\Tests\\' . basename($file, '.php');
    foreach (get_class_methods($class) as $method) {
        if (!str_starts_with($method, 'test')) {
            continue;
        }
        $name = basename($file, '.php') . '::' . $method;
        if ($filter !== '' && !str_contains($name, $filter)) {
            continue;
        }
        /** @var TestCase $case */
        $case = new $class();
        try {
            $case->$method();
            $passed++;
            echo "  ok    $name\n";
        } catch (Skipped $e) {
            $skipped++;
            echo "  skip  $name: {$e->getMessage()}\n";
        } catch (AssertionFailed $e) {
            $failed++;
            echo "  FAIL  $name: {$e->getMessage()}\n";
        } catch (\Throwable $e) {
            $failed++;
            echo "  ERROR $name: " . get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
        }
        $assertions += $case->assertions;
    }
}
printf("\n%d passed, %d failed, %d skipped, %d assertions, %.2f s\n", $passed, $failed, $skipped, $assertions, microtime(true) - $start);
exit($failed > 0 ? 1 : 0);
