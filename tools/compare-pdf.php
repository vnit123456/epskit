<?php

declare(strict_types=1);

/**
 * Internal check of EPS → PDF on local sample folders (never committed): converts each EPS, renders both the
 * EPS and our PDF with a reference renderer (Ghostscript, used as a black box) at the same resolution, and
 * measures the pixel difference.
 *
 *   php tools/compare-pdf.php --gs=path/to/gswin64c.exe [--dpi=160] [--out=local/pdf] [--filter=text] [--resources=DIR|none] <dir|file> [...]
 */

use Epskit\EpsFile;
use Epskit\EpskitException;
use Epskit\EpsToPdf;

require __DIR__ . '/../tests/bootstrap.php';
require __DIR__ . '/resources.php';
ini_set('memory_limit', '1G');

$gs = null;
$dpi = 160;
$out = __DIR__ . '/../local/pdf';
$filter = null;
$paths = [];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--gs=')) {
        $gs = substr($arg, 5);
    } elseif (str_starts_with($arg, '--dpi=')) {
        $dpi = (int) substr($arg, 6);
    } elseif (str_starts_with($arg, '--out=')) {
        $out = substr($arg, 6);
    } elseif (str_starts_with($arg, '--filter=')) {
        $filter = substr($arg, 9);
    } elseif (str_starts_with($arg, '--resources=')) {
        // read by toolFontResources()
    } else {
        $paths[] = $arg;
    }
}
if ($gs === null || $paths === []) {
    fwrite(STDERR, "usage: php tools/compare-pdf.php --gs=gswin64c.exe [--dpi=160] <dir|file>...\n");
    exit(1);
}
@mkdir($out, 0777, true);
$fontResources = toolFontResources($argv);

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

$seen = [];
$rows = [];
foreach ($files as $path) {
    if ($filter !== null && !str_contains($path, $filter)) {
        continue;
    }
    $data = file_get_contents($path);
    if (!str_starts_with($data, "\xC5\xD0\xD3\xC6") && strpos(substr($data, 0, 1024), '%!PS') === false) {
        continue;
    }
    $hash = substr(sha1($data), 0, 10);
    if (isset($seen[$hash])) {
        continue;
    }
    $seen[$hash] = true;
    try {
        $eps = EpsFile::fromString($data);
    } catch (EpskitException) {
        continue;
    }
    if (!$eps->isEpsf()) {
        continue;
    }
    $bb = $eps->boundingBox();
    $result = (new EpsToPdf(fontResources: $fontResources))->convert($eps);
    $pdfPath = "$out/$hash.pdf";
    file_put_contents($pdfPath, $result->pdf);
    $row = ['file' => $path, 'hash' => $hash, 'complete' => $result->complete, 'ms' => $result->milliseconds,
        'counts' => $result->counts, 'warnings' => $result->warnings, 'failure' => $result->failure];
    if ($bb !== null && $bb[2] > $bb[0] && $bb[3] > $bb[1]) {
        $ref = "$out/$hash.ref.png";
        $ours = "$out/$hash.pdf.png";
        render($gs, $path, $ref, $dpi, true);
        render($gs, $pdfPath, $ours, $dpi, false);
        $row += compare($ref, $ours);
    }
    $rows[] = $row;
    printf("%-36s %-5s %5d ms  %s  %s\n", substr(basename($path), 0, 36), $result->complete ? 'ok' : 'FAIL', $result->milliseconds,
        isset($row['meanDiff']) ? sprintf('diff %5.2f  >32: %5.2f%%', $row['meanDiff'], $row['pctOver32']) : 'no bbox             ',
        implode('; ', $result->warnings));
}
file_put_contents("$out/report.json", json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));

function render(string $gs, string $in, string $png, int $dpi, bool $eps): void
{
    @unlink($png);
    $cmd = sprintf('"%s" -q -dSAFER -dBATCH -dNOPAUSE %s -sDEVICE=png16m -r%d -dTextAlphaBits=4 -dGraphicsAlphaBits=4 -sOutputFile=%s %s 2>&1',
        $gs, $eps ? '-dEPSCrop' : '', $dpi, escapeshellarg($png), escapeshellarg($in));
    exec($cmd);
}

/** @return array<string, float|string> */
function compare(string $refPng, string $oursPng): array
{
    if (!is_file($refPng) || !is_file($oursPng)) {
        return ['meanDiff' => -1.0, 'pctOver32' => -1.0, 'note' => 'render failed'];
    }
    $a = imagecreatefromstring((string) file_get_contents($refPng));
    $b = imagecreatefromstring((string) file_get_contents($oursPng));
    $w = imagesx($a);
    $h = imagesy($a);
    $sizes = $w . 'x' . $h . ' vs ' . imagesx($b) . 'x' . imagesy($b);
    if (imagesx($b) !== $w || imagesy($b) !== $h) {
        $b = imagescale($b, $w, $h, IMG_BILINEAR_FIXED);
    }
    $step = max(1, (int) floor(max($w, $h) / 600)); // sample at most ~600 px per side
    $sum = 0;
    $over = 0;
    $n = 0;
    for ($y = 0; $y < $h; $y += $step) {
        for ($x = 0; $x < $w; $x += $step) {
            $ca = imagecolorat($a, $x, $y);
            $cb = imagecolorat($b, $x, $y);
            $d = (abs((($ca >> 16) & 255) - (($cb >> 16) & 255)) + abs((($ca >> 8) & 255) - (($cb >> 8) & 255)) + abs(($ca & 255) - ($cb & 255))) / 3;
            $sum += $d;
            $over += $d > 32 ? 1 : 0;
            $n++;
        }
    }

    return ['meanDiff' => $sum / $n, 'pctOver32' => 100 * $over / $n, 'sizes' => $sizes];
}
