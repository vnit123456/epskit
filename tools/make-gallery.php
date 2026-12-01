<?php

declare(strict_types=1);

/**
 * Builds a self-contained HTML page from the output of tools/check-samples.php: for every file, the
 * preview epskit extracted next to the reference rendering (when available), with sizes and timings.
 * The page embeds the images, so keep it local (it shows the sample files themselves).
 *
 *   php tools/make-gallery.php [--in=local/samples] [--out=local/gallery.html] [--highlight=substring]
 */

use Epskit\EpsFile;
use Epskit\EpskitException;

require __DIR__ . '/../tests/bootstrap.php';
ini_set('memory_limit', '1G');

$in = __DIR__ . '/../local/samples';
$out = __DIR__ . '/../local/gallery.html';
$highlight = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--in=')) {
        $in = substr($arg, 5);
    } elseif (str_starts_with($arg, '--out=')) {
        $out = substr($arg, 6);
    } elseif (str_starts_with($arg, '--highlight=')) {
        $highlight = substr($arg, 12);
    }
}
$report = json_decode((string) file_get_contents($in . '/report.json'), true);
if (!is_array($report)) {
    fwrite(STDERR, "Cannot read $in/report.json (run tools/check-samples.php first)\n");
    exit(1);
}

const THUMB = 220;

$groups = [];
foreach ($report['files'] as $f) {
    $creator = (string) ($f['creator'] ?? '');
    $name = basename($f['file']);
    $bb = null;
    try {
        $bb = EpsFile::fromFile($f['file'])->boundingBox();
    } catch (EpskitException) {
    }
    $cms = null;
    if ($bb !== null && $bb[2] - $bb[0] > 0 && $bb[3] - $bb[1] > 0) {
        $cms = [(int) round(($bb[2] - $bb[0]) * 160 / 72), (int) round(($bb[3] - $bb[1]) * 160 / 72)];
    }
    $best = $f['best'] ?? null;
    $bestLong = $best !== null && preg_match('/ (\d+)x(\d+)/', $best, $m) === 1 ? max((int) $m[1], (int) $m[2]) : 0;
    $isAi = !($f['epsf'] ?? false);
    if (stripos($creator, 'Photoshop') !== false) {
        $group = 'Photoshop EPS';
    } elseif (stripos($creator, 'Illustrator') !== false) {
        $group = str_contains((string) $best, 'xmp') ? 'Illustrator CS5 trở lên' : 'Illustrator 3–8 (EPS và .ai dạng PostScript)';
    } else {
        $group = 'Phần mềm khác';
    }
    $real = $highlight !== null && str_contains($f['file'], $highlight);
    if ($real) {
        $group = 'File được đánh dấu (' . $group . ')';
    }
    $gsPng = isset($f['pngFile']) ? str_replace('.png', '.gs.png', $f['pngFile']) : null;
    $groups[$group][] = [
        'name' => $name . ($isAi ? ' (.ai)' : ''),
        'creator' => preg_replace('/^Adobe |\(R\)|\(TM\)|[()\\\\]/', '', $creator),
        'best' => $best,
        'previews' => $f['previews'] ?? [],
        'ms' => $f['ms'] ?? 0,
        'cms' => $cms,
        'enough' => $cms === null ? null : $bestLong >= max($cms),
        'diff' => $f['gs']['meanDiff'] ?? null,
        'ours' => isset($f['pngFile']) && is_file($f['pngFile']) ? thumb($f['pngFile']) : null,
        'gs' => $gsPng !== null && is_file($gsPng) ? thumb($gsPng) : null,
        'error' => $f['error'] ?? null,
    ];
}
$order = ['File được đánh dấu', 'Illustrator CS5', 'Photoshop', 'Illustrator 3', 'Phần mềm khác'];
uksort($groups, static function (string $a, string $b) use ($order): int {
    $rank = static function (string $g) use ($order): int {
        foreach ($order as $i => $p) {
            if (str_starts_with($g, $p)) {
                return $i;
            }
        }

        return 99;
    };

    return $rank($a) <=> $rank($b);
});

$total = count($report['files']);
$withPreview = count(array_filter($report['files'], static fn ($f) => isset($f['best'])));
$h = static fn (?string $s): string => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

ob_start();
?>
<!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>epskit — kết quả lấy ảnh EPS</title>
<style>
  :root { --bg: #f6f7f9; --card: #fff; --text: #1d2330; --muted: #667085; --line: #e3e6eb; --ok: #12805c; --warn: #b54708; --bad: #b42318; }
  @media (prefers-color-scheme: dark) { :root { --bg: #15181e; --card: #1e232b; --text: #e7e9ee; --muted: #98a2b3; --line: #2f3540; --ok: #47cd89; --warn: #fdb022; --bad: #f97066; } }
  * { box-sizing: border-box; }
  body { margin: 0; padding: 24px 16px 48px; background: var(--bg); color: var(--text); font: 14px/1.5 system-ui, "Segoe UI", sans-serif; }
  main { max-width: 1200px; margin: 0 auto; }
  h1 { font-size: 22px; margin: 0 0 4px; }
  h2 { font-size: 17px; margin: 32px 0 12px; }
  .lead { color: var(--muted); margin: 0 0 16px; }
  .stats { display: flex; flex-wrap: wrap; gap: 12px; margin-bottom: 8px; }
  .stat { background: var(--card); border: 1px solid var(--line); border-radius: 10px; padding: 10px 14px; min-width: 150px; }
  .stat b { display: block; font-size: 20px; }
  .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 500px), 1fr)); gap: 12px; }
  .card { background: var(--card); border: 1px solid var(--line); border-radius: 10px; padding: 12px; }
  .name { font-weight: 600; word-break: break-all; }
  .meta { color: var(--muted); font-size: 12.5px; margin: 2px 0 8px; }
  .pair { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
  figure { margin: 0; }
  figcaption { font-size: 12px; color: var(--muted); margin-bottom: 4px; }
  .img { background: #fff; border: 1px solid var(--line); border-radius: 6px; height: 232px; display: flex; align-items: center; justify-content: center; overflow: hidden; }
  .img img { max-width: 100%; max-height: 100%; image-rendering: auto; }
  .none { color: #98a2b3; font-size: 12.5px; text-align: center; padding: 8px; }
  .tags { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; font-size: 12px; }
  .tag { border: 1px solid var(--line); border-radius: 999px; padding: 1px 8px; }
  .ok { color: var(--ok); border-color: currentColor; }
  .warn { color: var(--warn); border-color: currentColor; }
  .bad { color: var(--bad); border-color: currentColor; }
</style>
</head>
<body>
<main>
<h1>epskit — kết quả lấy ảnh có sẵn trong EPS</h1>
<p class="lead">Trái: ảnh epskit lấy ra (không chạy PostScript). Phải: ảnh Ghostscript 9.18 vẽ cùng file, làm đáp án. Ảnh đã thu nhỏ để xem; số liệu ghi theo kích thước thật.</p>
<div class="stats">
  <div class="stat"><b><?= $total ?></b>file PostScript khác nhau</div>
  <div class="stat"><b><?= $withPreview ?></b>file lấy được ảnh</div>
  <div class="stat"><b><?= $total - $withPreview ?></b>file chưa có ảnh (cần bước 2)</div>
</div>
<?php foreach ($groups as $group => $items): ?>
<h2><?= $h($group) ?> — <?= count($items) ?> file</h2>
<div class="grid">
<?php foreach ($items as $it): ?>
  <div class="card">
    <div class="name"><?= $h($it['name']) ?></div>
    <div class="meta"><?= $h($it['creator']) ?></div>
    <div class="pair">
      <figure><figcaption>epskit<?= $it['best'] ? ': ' . $h($it['best']) . ' px' : '' ?></figcaption>
        <div class="img"><?= $it['ours'] ? '<img alt="" src="' . $it['ours'] . '">' : '<div class="none">' . ($it['error'] ? $h($it['error']) : 'Không có ảnh sẵn trong file') . '</div>' ?></div></figure>
      <figure><figcaption>Ghostscript 9.18</figcaption>
        <div class="img"><?= $it['gs'] ? '<img alt="" src="' . $it['gs'] . '">' : '<div class="none">' . ($it['cms'] === null ? 'BoundingBox rỗng (file trống) nên không vẽ' : 'Chưa so (file không có ảnh sẵn)') . '</div>' ?></div></figure>
    </div>
    <div class="tags">
      <?php if ($it['cms'] !== null): ?>
        <span class="tag">CMS 160 dpi: <?= $it['cms'][0] ?>×<?= $it['cms'][1] ?> px</span>
        <?php if ($it['best']): ?><span class="tag <?= $it['enough'] ? 'ok' : 'warn' ?>"><?= $it['enough'] ? 'Ảnh đủ lớn so với CMS' : 'Ảnh nhỏ hơn CMS' ?></span><?php endif; ?>
      <?php else: ?>
        <span class="tag">BoundingBox rỗng</span>
      <?php endif; ?>
      <?php if ($it['diff'] !== null): ?><span class="tag <?= $it['diff'] < 1 ? 'ok' : ($it['diff'] < 15 ? '' : 'warn') ?>">Lệch so với gs: <?= number_format($it['diff'], 1) ?>/255</span><?php endif; ?>
      <span class="tag"><?= (int) $it['ms'] ?> ms</span>
    </div>
  </div>
<?php endforeach; ?>
</div>
<?php endforeach; ?>
</main>
</body>
</html>
<?php
file_put_contents($out, (string) ob_get_clean());
printf("%s (%d KB)\n", realpath($out) ?: $out, intdiv((int) filesize($out), 1024));

/** Scales an image to fit THUMB×THUMB on white and returns it as a JPEG data URI. */
function thumb(string $png): ?string
{
    $src = @imagecreatefromstring((string) file_get_contents($png));
    if ($src === false) {
        return null;
    }
    $w = imagesx($src);
    $h = imagesy($src);
    $scale = min(1.0, THUMB / max($w, $h));
    $tw = max(1, (int) round($w * $scale));
    $th = max(1, (int) round($h * $scale));
    $dst = imagecreatetruecolor($tw, $th);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $tw, $th, $w, $h);
    ob_start();
    imagejpeg($dst, null, 85);

    return 'data:image/jpeg;base64,' . base64_encode((string) ob_get_clean());
}
