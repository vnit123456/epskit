<?php

declare(strict_types=1);

/**
 * Builds a self-contained HTML page from the output of tools/compare-thumbs.php: the files whose thumbnail
 * differs most from the reference renderer, each with epskit's image, the reference image and a map of the
 * differences. The page embeds the images (customer files): keep it local.
 *
 *   php tools/make-thumb-gallery.php [--in=local/thumbs-all2] [--out=local/thumb-gallery.html] [--top=80] [--min=5]
 */

require __DIR__ . '/../tests/bootstrap.php';
ini_set('memory_limit', '2G');

$in = __DIR__ . '/../local/thumbs-all2';
$out = __DIR__ . '/../local/thumb-gallery.html';
$top = 80;
$min = 5.0;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--(in|out|top|min)=(.+)$/', $arg, $m) === 1) {
        ${$m[1]} = in_array($m[1], ['top'], true) ? (int) $m[2] : ($m[1] === 'min' ? (float) $m[2] : $m[2]);
    }
}
$rows = json_decode((string) file_get_contents("$in/report.json"), true);
if (!is_array($rows)) {
    fwrite(STDERR, "cannot read $in/report.json (run tools/compare-thumbs.php first)\n");
    exit(1);
}

const SIDE = 360;

$diffs = array_filter($rows, static fn (array $r): bool => ($r['meanDiff'] ?? -1) >= $min);
usort($diffs, static fn (array $a, array $b): int => $b['meanDiff'] <=> $a['meanDiff']);
$diffs = array_slice($diffs, 0, $top);
$failed = array_values(array_filter($rows, static fn (array $r): bool => ($r['meanDiff'] ?? 0) < 0));

$buckets = ['< 2' => 0, '2–5' => 0, '5–10' => 0, '10–20' => 0, '≥ 20' => 0, 'gs failed' => 0];
foreach ($rows as $r) {
    $d = $r['meanDiff'] ?? -1;
    $k = $d < 0 ? 'gs failed' : ($d < 2 ? '< 2' : ($d < 5 ? '2–5' : ($d < 10 ? '5–10' : ($d < 20 ? '10–20' : '≥ 20'))));
    $buckets[$k]++;
}

$h = static fn (?string $s): string => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

/** @return array{string, string, string}|null data URIs: ours, reference, difference map */
function images(string $ours, string $ref): ?array
{
    $a = is_file($ours) ? @imagecreatefromstring((string) file_get_contents($ours)) : false;
    $b = is_file($ref) ? @imagecreatefromstring((string) file_get_contents($ref)) : false;
    if ($a === false && $b === false) {
        return null;
    }
    $base = $b !== false ? $b : $a;
    $w = imagesx($base);
    $hh = imagesy($base);
    $scale = min(1.0, SIDE / max($w, $hh));
    $tw = max(1, (int) round($w * $scale));
    $th = max(1, (int) round($hh * $scale));
    $small = static function ($im) use ($tw, $th) {
        if ($im === false) {
            return false;
        }
        $d = imagecreatetruecolor($tw, $th);
        imagefill($d, 0, 0, 0xFFFFFF);
        imagecopyresampled($d, $im, 0, 0, 0, 0, $tw, $th, imagesx($im), imagesy($im));

        return $d;
    };
    $sa = $small($a);
    $sb = $small($b);
    $map = null;
    if ($sa !== false && $sb !== false) {
        $map = imagecreatetruecolor($tw, $th);
        for ($y = 0; $y < $th; $y++) {
            for ($x = 0; $x < $tw; $x++) {
                $p = imagecolorat($sa, $x, $y);
                $q = imagecolorat($sb, $x, $y);
                $d = (abs((($p >> 16) & 255) - (($q >> 16) & 255)) + abs((($p >> 8) & 255) - (($q >> 8) & 255)) + abs(($p & 255) - ($q & 255))) / 3;
                $gray = (int) (235 + (((($q >> 16) & 255) + (($q >> 8) & 255) + ($q & 255)) / 3) * 20 / 255); // faint reference
                imagesetpixel($map, $x, $y, $d > 32 ? 0xE0301E : ($d > 8 ? 0xF5A623 : (min(255, $gray) * 0x010101)));
            }
        }
    }
    $uri = static function ($im): string {
        if ($im === false || $im === null) {
            return '';
        }
        ob_start();
        imagepng($im, null, 9);

        return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
    };

    return [$uri($sa), $uri($sb), $uri($map)];
}

ob_start();
?>
<!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>So sánh thumbnail epskit và Ghostscript</title>
<style>
  :root { --bg: #f6f7f9; --card: #fff; --text: #1d2330; --muted: #667085; --line: #e3e6eb; --bad: #c8321e; --warn: #b54708; }
  @media (prefers-color-scheme: dark) { :root { --bg: #15181e; --card: #1e232b; --text: #e7e9ee; --muted: #98a2b3; --line: #2f3540; --bad: #f97066; --warn: #fdb022; } }
  * { box-sizing: border-box; }
  body { margin: 0; padding: 24px 16px 48px; background: var(--bg); color: var(--text); font: 14px/1.5 system-ui, "Segoe UI", sans-serif; }
  main { max-width: 1240px; margin: 0 auto; }
  h1 { font-size: 22px; margin: 0 0 4px; }
  h2 { font-size: 17px; margin: 28px 0 10px; }
  .lead { color: var(--muted); margin: 0 0 14px; max-width: 80ch; }
  .stats { display: flex; flex-wrap: wrap; gap: 10px; margin: 10px 0 6px; }
  .stat { background: var(--card); border: 1px solid var(--line); border-radius: 10px; padding: 8px 12px; min-width: 110px; }
  .stat b { display: block; font-size: 19px; }
  .legend { display: flex; flex-wrap: wrap; gap: 14px; color: var(--muted); font-size: 12.5px; margin-bottom: 8px; }
  .sw { display: inline-block; width: 12px; height: 12px; border-radius: 3px; vertical-align: -2px; margin-right: 4px; }
  .card { background: var(--card); border: 1px solid var(--line); border-radius: 10px; padding: 12px; margin-bottom: 12px; }
  .head { display: flex; flex-wrap: wrap; gap: 6px 14px; align-items: baseline; margin-bottom: 8px; }
  .name { font-weight: 600; word-break: break-all; }
  .score { font-weight: 700; color: var(--warn); }
  .score.bad { color: var(--bad); }
  .meta { color: var(--muted); font-size: 12.5px; }
  .row { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; }
  figure { margin: 0; }
  figcaption { font-size: 12px; color: var(--muted); margin-bottom: 4px; }
  .img { background: #fff; border: 1px solid var(--line); border-radius: 6px; height: 260px; display: flex; align-items: center; justify-content: center; overflow: hidden; }
  .img img { max-width: 100%; max-height: 100%; image-rendering: auto; cursor: zoom-in; }
  .none { color: #98a2b3; font-size: 12.5px; padding: 8px; text-align: center; }
  @media (max-width: 760px) { .row { grid-template-columns: 1fr; } .img { height: 200px; } }
  dialog { border: 0; padding: 0; background: transparent; max-width: 96vw; }
  dialog img { max-width: 96vw; max-height: 90vh; background: #fff; image-rendering: pixelated; }
  dialog::backdrop { background: rgba(0,0,0,.75); }
</style>
</head>
<body>
<main>
<h1>So sánh thumbnail: epskit (PDFium) và Ghostscript 9.18</h1>
<p class="lead">Ảnh ở 160 dpi như CMS. Số "lệch" là độ khác trung bình mỗi điểm ảnh trên thang 0–255 (0 = giống hệt). Trang này liệt kê <?= count($diffs) ?> file lệch nhiều nhất (từ <?= $h((string) $min) ?> trở lên). Bấm vào ảnh để xem to.</p>
<div class="stats">
<?php foreach ($buckets as $k => $v): ?>
  <div class="stat"><b><?= $v ?></b>lệch <?= $h($k) ?></div>
<?php endforeach; ?>
</div>
<div class="legend">
  <span><span class="sw" style="background:#E0301E"></span>khác rõ (&gt; 32/255)</span>
  <span><span class="sw" style="background:#F5A623"></span>khác nhẹ (8–32)</span>
  <span><span class="sw" style="background:#ddd"></span>giống</span>
</div>

<h2>File lệch nhiều nhất</h2>
<?php foreach ($diffs as $r):
    $imgs = images("$in/{$r['hash']}.thumb.png", "$in/{$r['hash']}.ref.png");
    $d = $r['meanDiff'];
?>
  <div class="card">
    <div class="head">
      <span class="name"><?= $h(basename($r['file'])) ?></span>
      <span class="score<?= $d >= 15 ? ' bad' : '' ?>">lệch <?= number_format($d, 1) ?>/255</span>
      <span class="meta"><?= $h($r['size'] ?? '') ?> px · epskit <?= (int) ($r['ms'] ?? 0) ?> ms · gs <?= (int) ($r['gsMs'] ?? 0) ?> ms</span>
      <?php if (!empty($r['warnings'])): ?><span class="meta"><?= $h(implode('; ', $r['warnings'])) ?></span><?php endif; ?>
    </div>
    <div class="row">
      <figure><figcaption>epskit</figcaption><div class="img"><?= $imgs && $imgs[0] ? '<img alt="" src="' . $imgs[0] . '">' : '<div class="none">không có ảnh</div>' ?></div></figure>
      <figure><figcaption>Ghostscript 9.18</figcaption><div class="img"><?= $imgs && $imgs[1] ? '<img alt="" src="' . $imgs[1] . '">' : '<div class="none">không có ảnh</div>' ?></div></figure>
      <figure><figcaption>Chỗ khác nhau</figcaption><div class="img"><?= $imgs && $imgs[2] ? '<img alt="" src="' . $imgs[2] . '">' : '<div class="none">—</div>' ?></div></figure>
    </div>
  </div>
<?php endforeach; ?>

<h2>File Ghostscript không vẽ được (<?= count($failed) ?>)</h2>
<p class="lead">Thường là file trống hoặc hỏng. Cột trái là kết quả của epskit nếu có.</p>
<?php foreach (array_slice($failed, 0, 24) as $r):
    $imgs = images("$in/{$r['hash']}.thumb.png", "$in/{$r['hash']}.ref.png");
?>
  <div class="card">
    <div class="head"><span class="name"><?= $h(basename($r['file'])) ?></span><span class="meta"><?= $h($r['note'] ?? ($r['error'] ?? '')) ?></span></div>
    <div class="row">
      <figure><figcaption>epskit</figcaption><div class="img"><?= $imgs && $imgs[0] ? '<img alt="" src="' . $imgs[0] . '">' : '<div class="none">' . $h($r['error'] ?? 'không có ảnh') . '</div>' ?></div></figure>
      <figure><figcaption>Ghostscript 9.18</figcaption><div class="img"><div class="none">gs không vẽ được</div></div></figure>
      <figure><figcaption>&nbsp;</figcaption><div class="img"><div class="none">—</div></div></figure>
    </div>
  </div>
<?php endforeach; ?>
</main>
<dialog id="zoom" onclick="this.close()"><img alt=""></dialog>
<script>
  document.querySelectorAll('.img img').forEach(function (im) {
    im.addEventListener('click', function () { var d = document.getElementById('zoom'); d.querySelector('img').src = im.src; d.showModal(); });
  });
</script>
</body>
</html>
<?php
file_put_contents($out, (string) ob_get_clean());
printf("%s (%d KB, %d files)\n", realpath($out) ?: $out, intdiv((int) filesize($out), 1024), count($diffs));
