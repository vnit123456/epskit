<?php

declare(strict_types=1);

/**
 * Internal check of the whole thumbnail pipeline on local sample folders (never committed): every EPS,
 * PostScript, PDF and .ai file is rendered by Thumbnailer (EpsToPdf + PDFium) and by a reference
 * renderer (Ghostscript, as a black box), and the two images are compared.
 *
 *   php -d extension=ffi -d ffi.enable=1 tools/compare-thumbs.php --gs=gswin64c.exe --pdfium=DIR
 *       [--dpi=160] [--out=local/thumbs] [--filter=text] <dir|file> [...]
 */

use Epskit\EpskitException;
use Epskit\Render\Pdfium;
use Epskit\Thumbnailer;

require __DIR__ . '/../tests/bootstrap.php';
ini_set('memory_limit', '2G');

$gs = null;
$pdfium = null;
$dpi = 160;
$out = __DIR__ . '/../local/thumbs';
$filter = null;
$paths = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--(gs|pdfium|dpi|out|filter)=(.*)$/', $arg, $m) === 1) {
        ${$m[1]} = $m[1] === 'dpi' ? (int) $m[2] : $m[2];
    } else {
        $paths[] = $arg;
    }
}
if ($gs === null || $paths === []) {
    fwrite(STDERR, "usage: php tools/compare-thumbs.php --gs=gswin64c.exe [--pdfium=DIR] [--dpi=160] <dir|file>...\n");
    exit(1);
}
@mkdir($out, 0777, true);
$renderer = Pdfium::renderer($pdfium);
$thumbnailer = new Thumbnailer($renderer);
echo get_class($renderer), "\n";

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
    $data = (string) file_get_contents($path);
    $isPdf = Thumbnailer::isPdf($data);
    if (!$isPdf && !str_starts_with($data, "\xC5\xD0\xD3\xC6") && strpos(substr($data, 0, 1024), '%!PS') === false) {
        continue;
    }
    $hash = substr(sha1($data), 0, 10);
    if (isset($seen[$hash])) {
        continue;
    }
    $seen[$hash] = true;
    $row = ['file' => $path, 'hash' => $hash, 'type' => $isPdf ? 'pdf' : 'ps'];
    $ours = "$out/$hash.thumb.png";
    $ref = "$out/$hash.ref.png";
    try {
        $thumb = $thumbnailer->fromString($data, $dpi);
        $thumb->save($ours);
        $row += ['ms' => $thumb->milliseconds, 'size' => $thumb->width . 'x' . $thumb->height, 'warnings' => $thumb->warnings(),
            'complete' => $thumb->conversion?->complete ?? true];
    } catch (EpskitException $e) {
        $row += ['error' => $e->getMessage()];
        @unlink($ours);
    }
    $t = microtime(true);
    @unlink($ref);
    exec(sprintf('"%s" -q -dSAFER -dBATCH -dNOPAUSE %s -sDEVICE=png16m -r%d -dTextAlphaBits=4 -dGraphicsAlphaBits=4 -sOutputFile=%s %s 2>&1',
        $gs, $isPdf ? '-dFirstPage=1 -dLastPage=1' : '-dEPSCrop', $dpi, escapeshellarg($ref), escapeshellarg($path)));
    $row['gsMs'] = (int) round((microtime(true) - $t) * 1000);
    $row += compareImages($ref, $ours);
    $rows[] = $row;
    printf("%-38s %-3s %6s ms (gs %6d)  %s  %s\n", substr(basename($path), 0, 38), $row['type'], $row['ms'] ?? '-', $row['gsMs'],
        isset($row['error']) ? 'ERROR ' . $row['error'] : sprintf('diff %6.2f', $row['meanDiff']), implode('; ', $row['warnings'] ?? []));
}
file_put_contents("$out/report.json", json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));

/** Mean absolute difference (0–255) of two images, the second scaled to the first's size. @return array<string, mixed> */
function compareImages(string $refPng, string $oursPng): array
{
    if (!is_file($refPng) || !is_file($oursPng)) {
        return ['meanDiff' => -1.0, 'note' => !is_file($refPng) ? 'reference failed' : 'ours failed'];
    }
    $a = @imagecreatefromstring((string) file_get_contents($refPng));
    $b = @imagecreatefromstring((string) file_get_contents($oursPng));
    if ($a === false || $b === false) {
        return ['meanDiff' => -1.0, 'note' => 'unreadable image'];
    }
    $w = imagesx($a);
    $h = imagesy($a);
    $sizes = $w . 'x' . $h . ' vs ' . imagesx($b) . 'x' . imagesy($b);
    if (abs(imagesx($b) - $w) > 2 || abs(imagesy($b) - $h) > 2) {
        return ['meanDiff' => -1.0, 'note' => 'size ' . $sizes];
    }
    if (imagesx($b) !== $w || imagesy($b) !== $h) {
        $b = imagescale($b, $w, $h, IMG_BILINEAR_FIXED);
    }
    $step = max(1, (int) floor(max($w, $h) / 600));
    $sum = 0;
    $n = 0;
    for ($y = 0; $y < $h; $y += $step) {
        for ($x = 0; $x < $w; $x += $step) {
            $ca = imagecolorat($a, $x, $y);
            $cb = imagecolorat($b, $x, $y);
            $sum += (abs((($ca >> 16) & 255) - (($cb >> 16) & 255)) + abs((($ca >> 8) & 255) - (($cb >> 8) & 255)) + abs(($ca & 255) - ($cb & 255))) / 3;
            $n++;
        }
    }

    return ['meanDiff' => $n > 0 ? $sum / $n : 0.0, 'sizes' => $sizes];
}
