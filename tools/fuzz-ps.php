<?php

declare(strict_types=1);

/**
 * Robustness check: runs the interpreter on randomly damaged copies of local sample files and reports any
 * "internal" failure (a PHP error inside the interpreter). PostScript errors are expected and fine.
 *
 *   php tools/fuzz-ps.php [--rounds=N] [--seed=N] [--pdf] <file> [<file> ...]   (--pdf: through the PDF device)
 */

use Epskit\EpsFile;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\Limits;
use Epskit\PostScript\NullDevice;

require __DIR__ . '/../tests/bootstrap.php';
ini_set('memory_limit', '1G');

$rounds = 50;
$pdf = false;
$seed = 1;
$files = [];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--rounds=')) {
        $rounds = (int) substr($arg, 9);
    } elseif ($arg === '--pdf') {
        $pdf = true;
    } elseif (str_starts_with($arg, '--seed=')) {
        $seed = (int) substr($arg, 7);
    } else {
        $files[] = $arg;
    }
}
mt_srand($seed);
$internal = 0;
$runs = 0;
$outcomes = [];
foreach ($files as $path) {
    $ps = EpsFile::fromFile($path)->postScript();
    $eof = strrpos($ps, '%%EOF');
    if ($eof !== false) {
        $ps = substr($ps, 0, $eof);
    }
    for ($r = 0; $r < $rounds; $r++) {
        $m = $ps;
        $edits = mt_rand(1, 20);
        for ($k = 0; $k < $edits; $k++) {
            if ($m === '') {
                break; // everything was deleted
            }
            $p = mt_rand(0, strlen($m) - 1);
            switch (mt_rand(0, 3)) {
                case 0: $m[$p] = chr(mt_rand(0, 255)); break;                                   // random byte
                case 1: $m = substr($m, 0, $p) . substr($m, $p + mt_rand(1, 200)); break;      // delete a run
                case 2: $m = substr($m, 0, $p) . substr($m, mt_rand(0, strlen($m) - 1), mt_rand(1, 200)) . substr($m, $p); break; // duplicate a run
                default: $m[$p] = ['{', '}', '(', ')', '<', '>', '[', ']', '/', '%'][mt_rand(0, 9)]; break; // delimiter noise
            }
        }
        $device = $pdf ? new Epskit\Pdf\PdfDevice() : new NullDevice();
        $vm = new Interpreter($device, new Limits(operations: 2_000_000, seconds: 5.0, memoryBytes: 900 * 1024 * 1024), Epskit\PostScript\FontResources::default());
        if ($device instanceof Epskit\Pdf\PdfDevice) {
            $device->attach($vm);
        }
        $vm->run($m);
        if ($device instanceof Epskit\Pdf\PdfDevice) {
            try {
                $device->finish([0, 0, 100, 100]);
            } catch (\Throwable $t) {
                $vm->failure = ['error' => 'internal', 'command' => 'finish: ' . $t->getMessage(), 'offset' => null];
            }
        }
        $runs++;
        $err = $vm->failure['error'] ?? 'ok';
        $outcomes[$err] = ($outcomes[$err] ?? 0) + 1;
        if ($err === 'internal') {
            $internal++;
            echo basename($path), " round $r: ", $vm->failure['command'], "\n";
        }
    }
}
arsort($outcomes);
echo "runs $runs, internal errors $internal\n", json_encode($outcomes), "\n";
exit($internal > 0 ? 1 : 0);
