<?php

declare(strict_types=1);

/**
 * Internal check of the PostScript interpreter on local sample folders (never committed):
 * runs the PostScript section of every EPS / PostScript file and reports where it stops.
 *
 *   php tools/run-ps.php [--out=local/ps-report.json] [--filter=substring] [--resources=DIR|none] <dir|file> [...]
 */

use Epskit\EpsFile;
use Epskit\EpskitException;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\NullDevice;

require __DIR__ . '/../tests/bootstrap.php';
require __DIR__ . '/resources.php';
ini_set('memory_limit', '1G');

$out = __DIR__ . '/../local/ps-report.json';
$filter = null;
$paths = [];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--out=')) {
        $out = substr($arg, 6);
    } elseif (str_starts_with($arg, '--filter=')) {
        $filter = substr($arg, 9);
    } elseif (str_starts_with($arg, '--resources=')) {
        // read by toolFontResources()
    } else {
        $paths[] = $arg;
    }
}

$files = [];
foreach ($paths as $p) {
    if (is_file($p)) {
        $files[] = $p;
        continue;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($p, FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->isFile()) {
            $files[] = $f->getPathname();
        }
    }
}

$fontResources = toolFontResources($argv);
$seen = [];
$rows = [];
$summary = ['files' => 0, 'ok' => 0, 'setupOk' => 0, 'errors' => []];
foreach ($files as $path) {
    if ($filter !== null && !str_contains($path, $filter)) {
        continue;
    }
    $data = file_get_contents($path);
    if (!str_starts_with($data, "\xC5\xD0\xD3\xC6") && strpos(substr($data, 0, 1024), '%!PS') === false) {
        continue;
    }
    $hash = sha1($data);
    if (isset($seen[$hash])) {
        continue;
    }
    $seen[$hash] = true;
    try {
        $ps = EpsFile::fromString($data)->postScript();
    } catch (EpskitException $e) {
        continue;
    }
    // Stop at the last %%EOF (Illustrator keeps private data after it).
    if (preg_match_all('/(?:^|[\r\n])%%EOF/', $ps, $m, PREG_OFFSET_CAPTURE) > 0) {
        $last = end($m[0]);
        $ps = substr($ps, 0, $last[1] + strlen($last[0]));
    }
    $endSetup = strpos($ps, '%%EndSetup');
    $endProlog = strpos($ps, '%%EndProlog');
    $boundary = $endSetup !== false ? $endSetup : ($endProlog !== false ? $endProlog : 0);

    $device = new NullDevice();
    $vm = new Interpreter($device, fontResources: $fontResources);
    $vm->traceErrors = true;
    $t0 = microtime(true);
    $ok = $vm->run($ps);
    $ms = (int) round((microtime(true) - $t0) * 1000);
    $offset = $vm->failure['offset'] ?? null;
    $inSetup = !$ok && $offset !== null && $offset <= $boundary;
    $row = [
        'file' => $path, 'ok' => $ok, 'ms' => $ms, 'ops' => $vm->opCount,
        'error' => $vm->failure['error'] ?? null, 'command' => $vm->failure['command'] ?? null, 'offset' => $offset,
        'where' => $ok ? null : ($inSetup ? 'prolog/setup' : 'body'),
        'context' => $ok || $offset === null ? null : substr($ps, max(0, $offset - 120), 160),
        'device' => $device->counts, 'warnings' => array_values($vm->warnings), 'errorLog' => $vm->errorLog,
    ];
    $rows[] = $row;
    $summary['files']++;
    $summary['ok'] += $ok ? 1 : 0;
    $summary['setupOk'] += ($ok || !$inSetup) ? 1 : 0;
    if (!$ok) {
        $key = $row['where'] . ': ' . $row['error'] . ' ' . $row['command'];
        $summary['errors'][$key] = ($summary['errors'][$key] ?? 0) + 1;
    }
    printf("%-4s %-38s %6d ms %9d ops  %s\n", $ok ? 'ok' : 'FAIL', substr(basename($path), 0, 38), $ms, $vm->opCount,
        $ok ? json_encode($device->counts) : "{$row['where']}: {$row['error']} {$row['command']} @{$offset}");
}
arsort($summary['errors']);
echo "\n", json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
@mkdir(dirname($out), 0777, true);
file_put_contents($out, json_encode(['summary' => $summary, 'files' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
