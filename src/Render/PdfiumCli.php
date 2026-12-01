<?php

declare(strict_types=1);

namespace Epskit\Render;

use Epskit\EpskitException;

/**
 * Renders PDF pages with pdfium-cli (github.com/klippa-app/pdfium-cli, MIT; PDFium runs inside it as
 * WebAssembly, so it is one executable with no other files). Used when FFI is not enabled. The document
 * goes to the program's standard input and the image comes back on its standard output, through temporary
 * files with ASCII names (pipes cannot be polled on Windows), so the source file's name does not matter.
 * Slower than PdfiumFfi: each call starts the program (about 2–3 s).
 */
final class PdfiumCli implements PdfRenderer
{
    /**
     * @param string $executable path of the pdfium-cli program
     * @param float $timeout seconds before the program is stopped
     */
    public function __construct(public readonly string $executable, private readonly float $timeout = 60.0)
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

    public function render(string $pdf, float $dpi = 160.0, string $format = self::PNG, int $page = 1, int $quality = 90,
        ?int $maxWidth = null, ?int $maxHeight = null): string
    {
        $cmd = [$this->executable, 'render', '-', '-', '--pages', (string) max(1, $page), '--dpi', (string) max(1, (int) round($dpi)),
            '--file-type', $format === self::JPEG ? 'jpeg' : 'png', '--quality', (string) max(1, min(100, $quality))];
        $dir = sys_get_temp_dir();
        $in = tempnam($dir, 'epk');
        $out = tempnam($dir, 'epk');
        $err = tempnam($dir, 'epk');
        if ($in === false || $out === false || $err === false) {
            throw new EpskitException('cannot create temporary files');
        }
        try {
            file_put_contents($in, $pdf);
            $proc = proc_open($cmd, [0 => ['file', $in, 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes, null, null, ['bypass_shell' => true]);
            if (!is_resource($proc)) {
                throw new EpskitException('cannot start pdfium-cli');
            }
            $deadline = microtime(true) + $this->timeout;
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
                    throw new EpskitException('pdfium-cli did not finish in ' . $this->timeout . ' s');
                }
                usleep(20_000);
            }
            proc_close($proc);
            $image = (string) file_get_contents($out);
            if ($code !== 0 || $image === '') {
                throw new EpskitException('pdfium-cli failed (' . $code . '): ' . trim(substr((string) file_get_contents($err), 0, 300)));
            }

            // the program cannot cap the size without giving up the resolution: larger images are scaled down
            return ImageSize::shrink($image, $format, $quality, $maxWidth, $maxHeight);
        } finally {
            @unlink($in);
            @unlink($out);
            @unlink($err);
        }
    }
}
