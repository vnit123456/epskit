<?php

declare(strict_types=1);

namespace Epskit\Render;

use Epskit\EpskitException;
use Epskit\PostScript\Limits;

/**
 * Renders PDF pages with pdfium-cli (github.com/klippa-app/pdfium-cli, MIT; PDFium runs inside it as
 * WebAssembly, so it is one executable with no other files). Used when FFI is not enabled, or to isolate
 * PDFium in its own process. The program is started without a shell, with the PDF file as an argument (a
 * document in memory is written to a temporary file first); the image comes back through a temporary
 * file (pipes cannot be polled on Windows). A time limit below max_execution_time stops a slow render.
 * Slower than PdfiumFfi: each call starts the program (about 2–3 s).
 */
final class PdfiumCli implements PdfRenderer
{
    /** PDF files up to this size are read to find their page size (see pageSize()). */
    private const BOX_SCAN = 16 << 20;

    /**
     * @param string $executable path of the pdfium-cli program
     * @param float|null $timeout seconds before the program is stopped; null: 60 s, or less when
     *        max_execution_time leaves less (PHP would otherwise stop the script while waiting)
     */
    public function __construct(public readonly string $executable, private readonly ?float $timeout = null)
    {
        if (!is_file($executable)) {
            throw new EpskitException('pdfium-cli not found: ' . $executable);
        }
        if (!function_exists('proc_open')) {
            throw new EpskitException('proc_open is disabled');
        }
        if (PHP_OS_FAMILY !== 'Windows' && !is_executable($executable)) {
            @chmod($executable, 0755); // archives (e.g. Composer zip downloads) may drop the executable bit
            clearstatcache(true, $executable);
            if (!is_executable($executable)) {
                throw new EpskitException('pdfium-cli is not executable: ' . $executable);
            }
        }
    }

    public function renderFile(string $path, float $dpi = 160.0, string $format = self::PNG, int $page = 1, int $quality = 90,
        ?int $maxWidth = null, ?int $maxHeight = null, float $sharpen = 0.0): string
    {
        if (!is_file($path)) {
            throw new EpskitException('cannot read ' . $path);
        }
        $size = (int) @filesize($path);
        $box = $page === 1 && $size > 0 && $size <= self::BOX_SCAN ? self::pageSize((string) @file_get_contents($path)) : null;

        return $this->run($path, $dpi, $format, $page, $quality, $maxWidth, $maxHeight, $box, $sharpen);
    }

    public function render(string $pdf, float $dpi = 160.0, string $format = self::PNG, int $page = 1, int $quality = 90,
        ?int $maxWidth = null, ?int $maxHeight = null, float $sharpen = 0.0): string
    {
        $in = tempnam(sys_get_temp_dir(), 'epk');
        if ($in === false || file_put_contents($in, $pdf) === false) {
            throw new EpskitException('cannot create a temporary file');
        }
        try {
            return $this->run($in, $dpi, $format, $page, $quality, $maxWidth, $maxHeight, $page === 1 ? self::pageSize($pdf) : null, $sharpen);
        } finally {
            @unlink($in);
        }
    }

    /**
     * Size in points of the only page of a simple PDF (one page object, its MediaBox written out, no CropBox,
     * rotation or object streams: the PDFs EpsToPdf writes), else null.
     *
     * @return array{float, float}|null
     */
    private static function pageSize(string $pdf): ?array
    {
        if (preg_match_all('~/Type\s*/Page(?![A-Za-z])~', $pdf) !== 1 || str_contains($pdf, '/ObjStm') || str_contains($pdf, '/CropBox')
            || preg_match('~/Rotate\s+-?[1-9]~', $pdf) === 1) {
            return null;
        }
        $n = '(-?\d*\.?\d+)';
        if (preg_match_all("~/MediaBox\\s*\\[\\s*$n\\s+$n\\s+$n\\s+$n\\s*\\]~", $pdf, $m, PREG_SET_ORDER) !== 1) {
            return null;
        }
        $w = abs((float) $m[0][3] - (float) $m[0][1]);
        $h = abs((float) $m[0][4] - (float) $m[0][2]);

        return $w > 0 && $h > 0 ? [$w, $h] : null;
    }

    /**
     * Runs the program on a PDF file (given as an argument: no shell, so any file name works).
     *
     * @param array{float, float}|null $box the page size in points when known: the image size is then given
     *        exactly. With only a resolution the program rounds the size up and stretches the page to it, which
     *        moves thin lines off the pixel grid (two grey pixels instead of one dark one).
     */
    private function run(string $in, float $dpi, string $format, int $page, int $quality, ?int $maxWidth, ?int $maxHeight, ?array $box,
        float $sharpen = 0.0): string
    {
        if (str_starts_with($in, '-')) {
            $in = './' . $in; // never read as an option
        }
        $size = ['--dpi', (string) max(1, (int) round($dpi))];
        if ($box !== null) {
            [$w, $h] = ImageSize::fit(max(1, (int) round($box[0] * $dpi / 72)), max(1, (int) round($box[1] * $dpi / 72)), $maxWidth, $maxHeight);
            $size = ['--max-width', (string) $w, '--max-height', (string) $h];
        }
        $cmd = [$this->executable, 'render', $in, '-', '--pages', (string) max(1, $page), ...$size,
            // sharpened afterwards: the program writes PNG (lossless), the requested format comes after
            '--file-type', $format === self::JPEG && $sharpen <= 0.0 ? 'jpeg' : 'png', '--quality', (string) max(1, min(100, $quality))];
        $dir = sys_get_temp_dir();
        $out = tempnam($dir, 'epk');
        $err = tempnam($dir, 'epk');
        if ($out === false || $err === false) {
            throw new EpskitException('cannot create temporary files');
        }
        try {
            $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes, null, null, ['bypass_shell' => true]);
            if (!is_resource($proc)) {
                throw new EpskitException('cannot start pdfium-cli');
            }
            fclose($pipes[0]); // the document is read from its file
            $left = Limits::secondsLeft();
            $timeout = $this->timeout ?? max(1.0, min(60.0, $left === null ? 60.0 : $left - 2.0));
            $deadline = microtime(true) + $timeout;
            $code = -1;
            while (true) {
                $status = proc_get_status($proc);
                if (!$status['running']) {
                    $code = $status['exitcode'];
                    break;
                }
                if (microtime(true) > $deadline) {
                    proc_terminate($proc);
                    proc_close($proc);
                    throw new EpskitException('pdfium-cli did not finish in ' . round($timeout, 1) . ' s');
                }
                usleep(20_000);
            }
            proc_close($proc);
            $image = (string) file_get_contents($out);
            if ($code !== 0 || $image === '') {
                throw new EpskitException('pdfium-cli failed (' . $code . '): ' . trim(substr((string) file_get_contents($err), 0, 300)));
            }

            // the program cannot cap the size without giving up the resolution: larger images are scaled down
            return ImageSize::shrink($image, $format, $quality, $maxWidth, $maxHeight, $sharpen);
        } finally {
            @unlink($out);
            @unlink($err);
        }
    }
}
