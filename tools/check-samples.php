<?php

declare(strict_types=1);

/**
 * Internal check on real-world sample folders (never committed). For every EPS found (by content):
 * extract previews, convert the best one to PNG, and optionally compare it with a Ghostscript rendering
 * used as a black-box reference.
 *
 *   php tools/check-samples.php [--gs=path/to/gswin64c.exe] [--out=local/samples] <dir> [<dir> ...]
 *
 * Output: one line per unique file, a summary, and local/samples/report.json + PNG files.
 */

use Epskit\EpsFile;
use Epskit\EpskitException;
use Epskit\PreviewExtractor;

require __DIR__ . '/../tests/bootstrap.php';
ini_set('memory_limit', '1G');

$gs = null;
$outDir = __DIR__ . '/../local/samples';
$dirs = [];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--gs=')) {
        $gs = substr($arg, 5);
    } elseif (str_starts_with($arg, '--out=')) {
        $outDir = substr($arg, 6);
    } else {
        $dirs[] = $arg;
    }
}
if ($dirs === []) {
    fwrite(STDERR, "usage: php tools/check-samples.php [--gs=gs.exe] [--out=dir] <dir>...\n");
    exit(1);
}
@mkdir($outDir, 0777, true);

$extractor = new PreviewExtractor();
$seen = [];
$rows = [];
foreach ($dirs as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) {
            continue;
        }
        $path = $f->getPathname();
        $data = file_get_contents($path);
        $head = substr($data, 0, 1024);
        if (!str_starts_with($data, "\xC5\xD0\xD3\xC6") && strpos($head, '%!PS') === false) {
            continue;
        }
        $hash = sha1($data);
        if (isset($seen[$hash])) {
            continue;
        }
        $seen[$hash] = $path;

        $row = ['file' => $path, 'size' => strlen($data)];
        $t0 = microtime(true);
        try {
            $eps = EpsFile::fromString($data);
            $creator = (string) $eps->dsc()->creator();
            $row['creator'] = $creator;
            $row['epsf'] = $eps->isEpsf();
            $set = $extractor->extract($eps);
            $row['previews'] = array_map(static fn ($p) => $p->source->value . ' ' . $p->width . 'x' . $p->height . ' ' . $p->format, $set->previews);
            $row['warnings'] = $set->warnings;
            $best = $set->best();
            if ($best !== null) {
                $png = $best->toPng();
                $row['best'] = $best->source->value . ' ' . $best->width . 'x' . $best->height;
                $row['pngFile'] = $outDir . '/' . substr($hash, 0, 10) . '.png';
                file_put_contents($row['pngFile'], $png);
                // Decode every other preview too, to exercise all decoders.
                foreach ($set->previews as $p) {
                    if ($p !== $best && $p->format !== 'wmf') {
                        try {
                            $p->toPng();
                        } catch (EpskitException $e) {
                            $row['warnings'][] = $p->source->value . ' decode: ' . $e->getMessage();
                        }
                    }
                }
            }
        } catch (EpskitException $e) {
            $row['error'] = $e->getMessage();
        }
        $row['ms'] = (int) round((microtime(true) - $t0) * 1000);

        if ($gs !== null && isset($row['pngFile'], $best)) {
            $row['gs'] = compareWithGs($gs, $path, $eps, $row['pngFile'], $outDir . '/' . substr($hash, 0, 10) . '.gs.png');
        }
        $rows[] = $row;
        printf("%-14s %-34s %-28s %5d ms %s%s\n",
            family($row['creator'] ?? ''), substr(basename($path), 0, 34), $row['best'] ?? ($row['error'] ?? 'no preview'), $row['ms'],
            isset($row['gs']) ? sprintf('diff %.1f / %.1f%%', $row['gs']['meanDiff'] ?? -1, $row['gs']['pctOver32'] ?? -1) : '',
            ($row['warnings'] ?? []) !== [] ? '  WARN ' . implode(' | ', $row['warnings']) : '');
    }
}

// Summary per family.
$summary = [];
foreach ($rows as $r) {
    $fam = family($r['creator'] ?? '');
    $s = &$summary[$fam];
    $s['files'] = ($s['files'] ?? 0) + 1;
    $s['errors'] = ($s['errors'] ?? 0) + (isset($r['error']) ? 1 : 0);
    $s['warnings'] = ($s['warnings'] ?? 0) + (($r['warnings'] ?? []) !== [] ? 1 : 0);
    $s['withPreview'] = ($s['withPreview'] ?? 0) + (isset($r['best']) ? 1 : 0);
    $long = isset($r['best']) && preg_match('/ (\d+)x(\d+)/', $r['best'], $m) === 1 ? max((int) $m[1], (int) $m[2]) : 0;
    $s['ge200'] = ($s['ge200'] ?? 0) + ($long >= 200 ? 1 : 0);
    $s['maxMs'] = max($s['maxMs'] ?? 0, $r['ms']);
    if (isset($r['gs']['meanDiff'])) {
        $s['gsMeanDiffMax'] = max($s['gsMeanDiffMax'] ?? 0, round($r['gs']['meanDiff'], 1));
    }
    unset($s);
}
echo "\n", json_encode($summary, JSON_PRETTY_PRINT), "\n";
file_put_contents($outDir . '/report.json', json_encode(['summary' => $summary, 'files' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));

function family(string $creator): string
{
    foreach (['Illustrator', 'Photoshop', 'InDesign', 'QuarkXPress', 'CorelDRAW', 'FreeHand'] as $app) {
        if (stripos($creator, $app) !== false) {
            return $app;
        }
    }

    return $creator === '' ? '(no creator)' : 'other';
}

/**
 * Renders the EPS with Ghostscript at the preview's pixel size and returns difference statistics
 * computed on both images scaled to at most 256 px (to absorb anti-aliasing and rounding).
 *
 * @return array<string, float|string>
 */
function compareWithGs(string $gs, string $epsPath, EpsFile $eps, string $ourPng, string $gsPng): array
{
    $ours = imagecreatefromstring((string) file_get_contents($ourPng));
    if ($ours === false) {
        return ['error' => 'cannot read our PNG'];
    }
    $w = imagesx($ours);
    $h = imagesy($ours);
    $bb = $eps->boundingBox();
    if ($bb === null || $bb[2] - $bb[0] <= 0 || $bb[3] - $bb[1] <= 0) {
        return ['error' => 'no bounding box'];
    }
    $rx = $w / ($bb[2] - $bb[0]) * 72;
    $ry = $h / ($bb[3] - $bb[1]) * 72;
    $cmd = sprintf('"%s" -q -dSAFER -dBATCH -dNOPAUSE -dEPSCrop -sDEVICE=png16m -r%.4fx%.4f -dTextAlphaBits=4 -dGraphicsAlphaBits=4 -sOutputFile=%s %s 2>&1',
        $gs, $rx, $ry, escapeshellarg($gsPng), escapeshellarg($epsPath));
    exec($cmd, $output, $code);
    if ($code !== 0 || !is_file($gsPng)) {
        return ['error' => 'gs failed: ' . implode(' ', array_slice($output, 0, 2))];
    }
    $ref = imagecreatefromstring((string) file_get_contents($gsPng));
    $scale = min(1.0, 256 / max($w, $h));
    $tw = max(1, (int) round($w * $scale));
    $th = max(1, (int) round($h * $scale));
    $a = flatten(imagescale($ours, $tw, $th, IMG_BILINEAR_FIXED), $tw, $th);
    $b = flatten(imagescale($ref, $tw, $th, IMG_BILINEAR_FIXED), $tw, $th);
    $sum = 0;
    $over = 0;
    for ($y = 0; $y < $th; $y++) {
        for ($x = 0; $x < $tw; $x++) {
            $ca = imagecolorat($a, $x, $y);
            $cb = imagecolorat($b, $x, $y);
            $d = (abs((($ca >> 16) & 255) - (($cb >> 16) & 255)) + abs((($ca >> 8) & 255) - (($cb >> 8) & 255)) + abs(($ca & 255) - ($cb & 255))) / 3;
            $sum += $d;
            $over += $d > 32 ? 1 : 0;
        }
    }

    return ['gsSize' => imagesx($ref) . 'x' . imagesy($ref), 'meanDiff' => $sum / ($tw * $th), 'pctOver32' => 100 * $over / ($tw * $th)];
}

/** Composites an image on white (previews may carry alpha) into a true-color image. */
function flatten(\GdImage $src, int $w, int $h): \GdImage
{
    $dst = imagecreatetruecolor($w, $h);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    imagecopy($dst, $src, 0, 0, 0, 0, $w, $h);

    return $dst;
}
