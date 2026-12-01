<?php

declare(strict_types=1);

/**
 * epskit web demo: upload an EPS file, see what epskit finds in it and download a PNG.
 *
 * Copy or include this file from a folder served by PHP (Apache, `php -S`…). It only answers requests
 * coming from the same computer, and never stores uploaded files (PHP deletes its temporary copy).
 */

use Epskit\EpsFile;
use Epskit\EpskitException;
use Epskit\EpsToPdf;
use Epskit\Preview;
use Epskit\PreviewExtractor;
use Epskit\PostScript\FontResources;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\NullDevice;

// Composer's autoloader when the package is installed, otherwise the src folder of this repository.
$composer = __DIR__ . '/../vendor/autoload.php';
if (is_file($composer)) {
    require $composer;
} else {
    spl_autoload_register(static function (string $class): void {
        if (str_starts_with($class, 'Epskit\\')) {
            $file = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, 7)) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });
}

if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit('This demo only answers requests from this computer.');
}
ini_set('memory_limit', '1024M');
set_time_limit(120);

/**
 * CMaps and substitute fonts for text whose font is not embedded: the bundled CMaps with the fonts of this
 * computer, or a folder named by EPSKIT_RESOURCES (Adobe's cmap-resources and fonts/NotoSansCJKjp-Regular.otf).
 */
function demoFontResources(): FontResources
{
    $dir = getenv('EPSKIT_RESOURCES');

    return is_string($dir) && is_dir($dir) ? FontResources::fromFolder($dir, ['Adobe-Japan1' => 'fonts/NotoSansCJKjp-Regular.otf']) : FontResources::default();
}

const CMS_DPI = 160; // resolution a content management system might use to render EPS at native size

$result = null;
$error = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $upload = $_FILES['eps'] ?? null;
    if ($upload === null || $upload['error'] !== UPLOAD_ERR_OK) {
        $error = 'Tải file lên không thành công (mã lỗi ' . ($upload['error'] ?? '?') . ').';
    } else {
        try {
            $result = analyse((string) file_get_contents($upload['tmp_name']), (string) $upload['name']);
        } catch (EpskitException $e) {
            $error = 'Không đọc được file: ' . $e->getMessage();
        }
    }
}

/** @return array<string, mixed> */
function analyse(string $data, string $name): array
{
    $r = ['name' => $name, 'size' => strlen($data)];

    // 1. Read the file and its header comments.
    $t0 = microtime(true);
    $eps = EpsFile::fromString($data);
    $dsc = $eps->dsc();
    $bb = $eps->boundingBox();
    $r['info'] = [
        'Header DOS EPS' => $eps->dosHeader() !== null ? 'có' : 'không',
        'EPSF' => $eps->isEpsf() ? 'có' : 'không',
        'Phần mềm tạo (%%Creator)' => (string) $dsc->creator(),
        'BoundingBox (pt)' => $bb === null ? '—' : implode(' ', array_map(static fn ($v) => round($v, 2), $bb)),
        'Kích thước hình vẽ' => $bb === null ? '—' : sprintf('%.1f × %.1f mm', ($bb[2] - $bb[0]) * 25.4 / 72, ($bb[3] - $bb[1]) * 25.4 / 72),
        'LanguageLevel' => (string) ($dsc->languageLevel() ?? '—'),
    ];

    // 2. Previews stored in the file, best first.
    $set = (new PreviewExtractor())->extract($eps);
    $r['previews'] = array_map(static fn (Preview $p) => [
        'source' => $p->source->value, 'size' => $p->width . ' × ' . $p->height, 'format' => $p->format,
    ], $set->previews);
    $r['warnings'] = $set->warnings;
    $best = $set->best();
    if ($best !== null) {
        $png = $best->toPng();
        $r['best'] = $best->source->value . ' ' . $best->width . ' × ' . $best->height . ' px';
        $r['png'] = $png;
        if ($bb !== null && $bb[2] > $bb[0] && $bb[3] > $bb[1]) {
            $tw = max(1, (int) round(($bb[2] - $bb[0]) * CMS_DPI / 72));
            $th = max(1, (int) round(($bb[3] - $bb[1]) * CMS_DPI / 72));
            $r['cmsSize'] = $tw . ' × ' . $th . ' px';
            $r['upscaled'] = $tw > $best->width || $th > $best->height;
            $r['cmsPng'] = resizeOnWhite($png, $tw, $th);
        }
    }
    $r['previewMs'] = (int) round((microtime(true) - $t0) * 1000);

    // 3. Run the PostScript program with the interpreter (no picture yet: that comes with the PDF writer).
    $ps = $eps->postScript();
    if (preg_match_all('/(?:^|[\r\n])%%EOF/', $ps, $m, PREG_OFFSET_CAPTURE) > 0) {
        $last = end($m[0]);
        $ps = substr($ps, 0, $last[1] + strlen($last[0]));
    }
    $device = new NullDevice();
    $vm = new Interpreter($device, fontResources: demoFontResources());
    $t0 = microtime(true);
    $ok = $vm->run($ps);
    $r['ps'] = [
        'ok' => $ok, 'ms' => (int) round((microtime(true) - $t0) * 1000), 'ops' => $vm->opCount,
        'device' => $device->counts, 'failure' => $vm->failure, 'warnings' => array_values($vm->warnings),
    ];

    // 4. EPS → PDF (missing Japanese fonts drawn with the substitute font when resources are available).
    $pdf = (new EpsToPdf(fontResources: demoFontResources()))->convert($eps);
    $r['pdf'] = ['data' => $pdf->pdf, 'complete' => $pdf->complete, 'failure' => $pdf->failure,
        'warnings' => $pdf->warnings, 'counts' => $pdf->counts, 'ms' => $pdf->milliseconds];

    return $r;
}

/** Resamples a PNG to the given size on a white background (what the CMS would store). */
function resizeOnWhite(string $png, int $w, int $h): string
{
    $src = imagecreatefromstring($png);
    $dst = imagecreatetruecolor($w, $h);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, imagesx($src), imagesy($src));
    ob_start();
    imagepng($dst);

    return (string) ob_get_clean();
}

function h(mixed $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function dataUri(string $png): string
{
    return 'data:image/png;base64,' . base64_encode($png);
}

$baseName = $result !== null ? pathinfo($result['name'], PATHINFO_FILENAME) : '';
?>
<!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>epskit demo</title>
<style>
  :root { --bg: #f6f7f9; --card: #fff; --text: #1d2330; --muted: #667085; --line: #e3e6eb; --ok: #12805c; --warn: #b54708; --accent: #2f5bd3; }
  @media (prefers-color-scheme: dark) { :root { --bg: #15181e; --card: #1e232b; --text: #e7e9ee; --muted: #98a2b3; --line: #2f3540; --ok: #47cd89; --warn: #fdb022; --accent: #7aa2ff; } }
  * { box-sizing: border-box; }
  body { margin: 0; padding: 24px 16px 48px; background: var(--bg); color: var(--text); font: 15px/1.55 system-ui, "Segoe UI", sans-serif; }
  main { max-width: 980px; margin: 0 auto; }
  h1 { font-size: 22px; margin: 0 0 4px; }
  h2 { font-size: 17px; margin: 0 0 10px; }
  p.lead { color: var(--muted); margin: 0 0 18px; }
  .card { background: var(--card); border: 1px solid var(--line); border-radius: 10px; padding: 16px; margin-bottom: 14px; }
  form { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
  button { background: var(--accent); color: #fff; border: 0; border-radius: 8px; padding: 8px 16px; font: inherit; cursor: pointer; }
  table { border-collapse: collapse; width: 100%; }
  th, td { text-align: left; padding: 6px 8px; border-bottom: 1px solid var(--line); vertical-align: top; }
  th { color: var(--muted); font-weight: 500; width: 230px; }
  .imgs { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 280px), 1fr)); gap: 14px; }
  .img { background: #fff; border: 1px solid var(--line); border-radius: 8px; padding: 8px; text-align: center; }
  .img img { max-width: 100%; max-height: 420px; }
  .ok { color: var(--ok); } .warn { color: var(--warn); } .muted { color: var(--muted); }
  pre { background: var(--bg); border: 1px solid var(--line); border-radius: 8px; padding: 12px; overflow-x: auto; font-size: 13px; }
  a.dl { display: inline-block; margin-top: 6px; }
</style>
</head>
<body>
<main>
<h1>epskit — chạy thử</h1>
<p class="lead">Chọn một file EPS: trang này cho thấy epskit đọc được gì, xuất PNG, và chạy thử bộ thông dịch PostScript. File không được lưu lại trên máy.</p>

<div class="card">
  <form method="post" enctype="multipart/form-data">
    <input type="file" name="eps" accept=".eps,.epsf,.ai,application/postscript" required>
    <button type="submit">Chạy</button>
  </form>
</div>

<?php if ($error !== null): ?>
<div class="card warn"><?= h($error) ?></div>
<?php endif; ?>

<?php if ($result !== null): ?>
<div class="card">
  <h2><?= h($result['name']) ?> <span class="muted">(<?= number_format($result['size'] / 1024, 0) ?> KB)</span></h2>
  <table>
    <?php foreach ($result['info'] as $k => $v): ?>
      <tr><th><?= h($k) ?></th><td><?= h($v) ?></td></tr>
    <?php endforeach; ?>
  </table>
</div>

<div class="card">
  <h2>1. Ảnh có sẵn trong file (<?= (int) $result['previewMs'] ?> ms)</h2>
  <?php if ($result['previews'] === []): ?>
    <p class="warn">File không có ảnh xem trước nào — cần bộ thông dịch (đang làm) để vẽ.</p>
  <?php else: ?>
    <table>
      <tr><th>Nguồn</th><td><b>Kích thước</b> · định dạng</td></tr>
      <?php foreach ($result['previews'] as $i => $p): ?>
        <tr><th><?= h($p['source']) ?><?= $i === 0 ? ' (tốt nhất)' : '' ?></th><td><?= h($p['size']) ?> px · <?= h($p['format']) ?></td></tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
  <?php foreach ($result['warnings'] as $w): ?><p class="warn"><?= h($w) ?></p><?php endforeach; ?>

  <?php if (isset($result['png'])): ?>
  <div class="imgs" style="margin-top:14px">
    <div class="img">
      <div class="muted">Ảnh tốt nhất: <?= h($result['best']) ?></div>
      <img alt="" src="<?= dataUri($result['png']) ?>">
      <div><a class="dl" download="<?= h($baseName) ?>.png" href="<?= dataUri($result['png']) ?>">Tải PNG</a></div>
    </div>
    <?php if (isset($result['cmsPng'])): ?>
    <div class="img">
      <div class="muted">Cỡ như CMS (<?= CMS_DPI ?> dpi): <?= h($result['cmsSize']) ?></div>
      <img alt="" src="<?= dataUri($result['cmsPng']) ?>">
      <div class="<?= $result['upscaled'] ? 'warn' : 'ok' ?>"><?= $result['upscaled'] ? 'Ảnh có sẵn nhỏ hơn cỡ CMS nên bị phóng to (có thể mờ)' : 'Ảnh có sẵn đủ lớn cho cỡ CMS' ?></div>
      <div><a class="dl" download="<?= h($baseName) ?>-160dpi.png" href="<?= dataUri($result['cmsPng']) ?>">Tải PNG cỡ CMS</a></div>
    </div>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</div>

<div class="card">
  <h2>2. Bộ thông dịch PostScript (<?= (int) $result['ps']['ms'] ?> ms)</h2>
  <p class="muted">Chạy toàn bộ chương trình PostScript trong file. Chưa ra ảnh: phần ghi PDF là bước tiếp theo (M2).</p>
  <table>
    <tr><th>Kết quả</th><td class="<?= $result['ps']['ok'] ? 'ok' : 'warn' ?>"><?= $result['ps']['ok'] ? 'Chạy hết, không lỗi' : 'Dừng vì lỗi ' . h($result['ps']['failure']['error'] ?? '') . ' tại ' . h($result['ps']['failure']['command'] ?? '') ?></td></tr>
    <tr><th>Số lệnh đã chạy</th><td><?= number_format($result['ps']['ops']) ?></td></tr>
    <tr><th>Thao tác vẽ gửi ra thiết bị</th><td>tô <?= $result['ps']['device']['fill'] ?> · nét <?= $result['ps']['device']['stroke'] ?> · ảnh <?= $result['ps']['device']['image'] ?> · gradient <?= $result['ps']['device']['shading'] ?></td></tr>
    <?php if ($result['ps']['warnings'] !== []): ?>
    <tr><th>Ghi chú</th><td><?= implode('<br>', array_map('h', $result['ps']['warnings'])) ?></td></tr>
    <?php endif; ?>
  </table>
</div>

<div class="card">
  <h2>3. Chuyển EPS → PDF (<?= (int) $result['pdf']['ms'] ?> ms)</h2>
  <p class="muted">Đã có nét vẽ, tô màu, viền, vùng cắt, ảnh (thô, JPEG, mặt nạ, màu pha), gradient, pattern và chữ dùng font nhúng (Type 1, Type 3). Chưa có chữ dùng font không nhúng (ví dụ tiếng Nhật) — phần đó sẽ thiếu trong PDF.</p>
  <table>
    <tr><th>Kết quả</th><td class="<?= $result['pdf']['complete'] ? 'ok' : 'warn' ?>"><?= $result['pdf']['complete'] ? 'Chạy hết' : 'Dừng vì lỗi ' . h($result['pdf']['failure']['error'] ?? '') . ' (PDF chứa phần đã vẽ trước lỗi)' ?></td></tr>
    <tr><th>Đã ghi vào PDF</th><td>tô <?= $result['pdf']['counts']['fill'] ?> · nét <?= $result['pdf']['counts']['stroke'] ?> · ảnh <?= $result['pdf']['counts']['image'] ?> · gradient <?= $result['pdf']['counts']['shading'] ?></td></tr>
    <?php if ($result['pdf']['warnings'] !== []): ?>
    <tr><th>Còn thiếu</th><td><?= implode('<br>', array_map('h', $result['pdf']['warnings'])) ?></td></tr>
    <?php endif; ?>
  </table>
  <iframe id="pdfview" title="PDF" style="width:100%;height:520px;border:1px solid var(--line);border-radius:8px;margin-top:12px;background:#fff"></iframe>
  <div><a class="dl" id="pdfdl" download="<?= h($baseName) ?>.pdf" href="#">Tải PDF</a></div>
  <script>
    (function () {
      var b64 = <?= json_encode(base64_encode($result['pdf']['data'])) ?>;
      var bin = atob(b64), bytes = new Uint8Array(bin.length);
      for (var i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
      var url = URL.createObjectURL(new Blob([bytes], {type: 'application/pdf'}));
      document.getElementById('pdfview').src = url;
      document.getElementById('pdfdl').href = url;
    })();
  </script>
</div>
<?php endif; ?>

<div class="card">
  <h2>Code mẫu để dùng trong dự án của bạn</h2>
  <p class="muted">Chỉ là ví dụ để đọc, trang này không chạy đoạn code dưới đây; thay <code>D:/path/…</code> bằng đường dẫn thật.</p>
<pre>use Epskit\EpsFile;
use Epskit\PreviewExtractor;

$eps  = EpsFile::fromFile('D:/path/file.eps');
$best = (new PreviewExtractor())->extract($eps)->best(200); // ảnh lớn nhất, cạnh dài ≥ 200 px

if ($best !== null) {
    file_put_contents('D:/path/file.png', $best->toPng());
}

// EPS → PDF; font không nhúng được vẽ bằng font thay thế (CMap có sẵn trong gói + font của máy)
$result = (new Epskit\EpsToPdf())->convert($eps);
file_put_contents('D:/path/file.pdf', $result->pdf);</pre>
</div>
</main>
</body>
</html>
