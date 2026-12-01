<?php

declare(strict_types=1);

namespace Epskit\Render;

use Epskit\EpskitException;
use Epskit\PostScript\Limits;

/**
 * Renders PDF pages with the PDFium library (pdfium.dll / libpdfium.so / libpdfium.dylib) called through
 * PHP's FFI extension, inside the PHP process. Needs ext-ffi enabled (ffi.enable=true, or "preload" on the
 * command line) and ext-gd for writing PNG / JPEG.
 *
 * - A file is read by PDFium block by block through a PHP stream (only what the page needs): large
 *   multi-page PDFs need no memory in PHP, and file names in any language work.
 * - Pages are rendered progressively with a time limit (by default below what max_execution_time leaves),
 *   so a page that takes too long ends with an EpskitException instead of PHP's fatal time-out.
 * - PDFium is not thread-safe: in thread-safe PHP builds renders are serialised with a lock file.
 *
 * A crash inside PDFium itself would end the PHP process; Epskit's "isolate" option uses the pdfium-cli
 * program instead for files from untrusted sources.
 */
final class PdfiumFfi implements PdfRenderer
{
    private const CDEF = '
        typedef void* FPDF_DOCUMENT;
        typedef void* FPDF_PAGE;
        typedef void* FPDF_BITMAP;
        typedef struct _IFSDK_PAUSE {
            int version;
            int (*NeedToPauseNow)(struct _IFSDK_PAUSE* pThis);
            void* user;
        } IFSDK_PAUSE;
        typedef struct {
            unsigned long m_FileLen;
            int (*m_GetBlock)(void* param, unsigned long position, unsigned char* pBuf, unsigned long size);
            void* m_Param;
        } FPDF_FILEACCESS;
        void FPDF_InitLibrary(void);
        FPDF_DOCUMENT FPDF_LoadMemDocument(const void* data_buf, int size, const char* password);
        FPDF_DOCUMENT FPDF_LoadCustomDocument(FPDF_FILEACCESS* pFileAccess, const char* password);
        void FPDF_CloseDocument(FPDF_DOCUMENT document);
        unsigned long FPDF_GetLastError(void);
        int FPDF_GetPageCount(FPDF_DOCUMENT document);
        FPDF_PAGE FPDF_LoadPage(FPDF_DOCUMENT document, int page_index);
        void FPDF_ClosePage(FPDF_PAGE page);
        float FPDF_GetPageWidthF(FPDF_PAGE page);
        float FPDF_GetPageHeightF(FPDF_PAGE page);
        FPDF_BITMAP FPDFBitmap_CreateEx(int width, int height, int format, void* first_scan, int stride);
        int FPDFBitmap_FillRect(FPDF_BITMAP bitmap, int left, int top, int width, int height, unsigned long color);
        void* FPDFBitmap_GetBuffer(FPDF_BITMAP bitmap);
        int FPDFBitmap_GetStride(FPDF_BITMAP bitmap);
        void FPDFBitmap_Destroy(FPDF_BITMAP bitmap);
        int FPDF_RenderPageBitmap_Start(FPDF_BITMAP bitmap, FPDF_PAGE page, int start_x, int start_y, int size_x, int size_y,
            int rotate, int flags, IFSDK_PAUSE* pause);
        int FPDF_RenderPage_Continue(FPDF_PAGE page, IFSDK_PAUSE* pause);
        void FPDF_RenderPage_Close(FPDF_PAGE page);
    ';
    private const BITMAP_BGR = 2;
    private const RENDER_ANNOTATIONS = 0x01;
    private const RENDER_TOBECONTINUED = 1;
    private const RENDER_FAILED = 3;
    private const ERRORS = [1 => 'unknown error', 2 => 'file not found or could not be opened', 3 => 'not a PDF or corrupted',
        4 => 'password required', 5 => 'unsupported security scheme', 6 => 'page not found'];

    /** @var array<string, \FFI> one initialised library per path */
    private static array $libraries = [];

    private \FFI $ffi;
    /** C structures with PHP callbacks, made once per renderer (FFI callbacks are only freed at the end of the request). */
    private \FFI\CData $pause;
    private \FFI\CData $access;
    /** @var resource|null the file PDFium is reading through $access */
    private $stream = null;
    private float $deadline = 0.0;

    /**
     * @param string $library path of pdfium.dll / libpdfium.so / libpdfium.dylib
     * @param int $maxPixels largest image rendered (width × height)
     * @param float|null $timeout seconds a page may take; null: 60 s, or less when max_execution_time leaves less
     */
    public function __construct(public readonly string $library, private readonly int $maxPixels = 100_000_000,
        private readonly ?float $timeout = null)
    {
        if (!self::ffiEnabled()) {
            throw new EpskitException('FFI is not enabled (extension=ffi, ffi.enable=true in php.ini)');
        }
        if (!extension_loaded('gd')) {
            throw new EpskitException('ext-gd is needed to write the rendered images');
        }
        if (!is_file($library)) {
            throw new EpskitException('PDFium library not found: ' . $library);
        }
        if (!isset(self::$libraries[$library])) {
            try {
                $ffi = \FFI::cdef(self::CDEF, $library);
            } catch (\FFI\Exception $e) {
                throw new EpskitException('cannot load PDFium: ' . $e->getMessage(), 0, $e);
            }
            $ffi->FPDF_InitLibrary();
            self::$libraries[$library] = $ffi;
        }
        $this->ffi = self::$libraries[$library];

        $this->pause = $this->ffi->new('IFSDK_PAUSE', false, true);
        $this->pause->version = 1;
        $this->pause->NeedToPauseNow = fn ($pThis): int => microtime(true) > $this->deadline ? 1 : 0;
        $this->access = $this->ffi->new('FPDF_FILEACCESS', false, true);
        $this->access->m_GetBlock = function ($param, $position, $buffer, $size): int {
            if ($this->stream === null || fseek($this->stream, (int) $position) !== 0) {
                return 0;
            }
            $data = '';
            while (strlen($data) < $size && !feof($this->stream)) {
                $chunk = fread($this->stream, (int) $size - strlen($data));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $data .= $chunk;
            }
            if (strlen($data) !== (int) $size) {
                return 0;
            }
            \FFI::memcpy($buffer, $data, (int) $size);

            return 1;
        };
    }

    public function __destruct()
    {
        \FFI::free($this->pause);
        \FFI::free($this->access);
    }

    /** True when FFI can be used in this PHP process. */
    public static function ffiEnabled(): bool
    {
        if (!extension_loaded('ffi')) {
            return false;
        }
        $enable = strtolower((string) ini_get('ffi.enable'));

        return in_array($enable, ['1', 'on', 'true', 'yes'], true) || ($enable === 'preload' && PHP_SAPI === 'cli');
    }

    public function render(string $pdf, float $dpi = 160.0, string $format = self::PNG, int $page = 1, int $quality = 90,
        ?int $maxWidth = null, ?int $maxHeight = null, float $sharpen = 0.0): string
    {
        $size = strlen($pdf);
        if ($size === 0) {
            throw new EpskitException('empty PDF');
        }

        // a copy for PDFium, which reads it until the document is closed; allocated outside memory_limit
        // (like PDFium's own memory), so a large PDF does not need twice its size from PHP
        $buf = $this->ffi->new("char[$size]", false, true);
        \FFI::memcpy($buf, $pdf, $size);
        try {
            return $this->renderWith(fn () => $this->ffi->FPDF_LoadMemDocument($buf, $size, null), $dpi, $format, $page, $quality, $maxWidth, $maxHeight, $sharpen);
        } finally {
            \FFI::free($buf);
        }
    }

    public function renderFile(string $path, float $dpi = 160.0, string $format = self::PNG, int $page = 1, int $quality = 90,
        ?int $maxWidth = null, ?int $maxHeight = null, float $sharpen = 0.0): string
    {
        $size = @filesize($path);
        $stream = @fopen($path, 'rb');
        if ($size === false || $stream === false) {
            throw new EpskitException('cannot read ' . $path);
        }
        if ($size === 0 || $size > 0xFFFFFFFF) {
            fclose($stream);
            throw new EpskitException($size === 0 ? 'empty PDF' : 'PDF files over 4 GB are not supported');
        }
        try {
            $this->access->m_FileLen = $size;

            return $this->renderWith(function () use ($stream) {
                $this->stream = $stream;

                return $this->ffi->FPDF_LoadCustomDocument(\FFI::addr($this->access), null);
            }, $dpi, $format, $page, $quality, $maxWidth, $maxHeight, $sharpen);
        } finally {
            $this->stream = null;
            fclose($stream);
        }
    }

    /** @param \Closure(): mixed $open opens the document (called inside the lock) */
    private function renderWith(\Closure $open, float $dpi, string $format, int $page, int $quality, ?int $maxWidth, ?int $maxHeight,
        float $sharpen = 0.0): string
    {
        $lock = ZEND_THREAD_SAFE ? @fopen(sys_get_temp_dir() . '/epskit-pdfium.lock', 'c') : false;
        if ($lock !== false) {
            flock($lock, LOCK_EX);
        }
        try {
            [$pixels, $w, $h] = $this->bitmap($open, $dpi, $page, $maxWidth, $maxHeight);
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }

        return self::encode($pixels, $w, $h, $format, $quality, $sharpen);
    }

    /**
     * @param \Closure(): mixed $open
     * @return array{string, int, int} 24-bit BGR rows padded to 4 bytes, width, height
     */
    private function bitmap(\Closure $open, float $dpi, int $page, ?int $maxWidth, ?int $maxHeight): array
    {
        $ffi = $this->ffi;
        $doc = null;
        $pg = null;
        $bmp = null;
        $rendering = false;
        try {
            $doc = $open();
            if ($doc === null) {
                $err = $ffi->FPDF_GetLastError();
                throw new EpskitException('PDFium cannot open the document: ' . (self::ERRORS[$err] ?? 'error ' . $err));
            }
            if ($page < 1 || $page > $ffi->FPDF_GetPageCount($doc)) {
                throw new EpskitException('the document has no page ' . $page);
            }
            $pg = $ffi->FPDF_LoadPage($doc, $page - 1);
            if ($pg === null) {
                throw new EpskitException('PDFium cannot load page ' . $page);
            }
            $w = max(1, (int) round($ffi->FPDF_GetPageWidthF($pg) * $dpi / 72));
            $h = max(1, (int) round($ffi->FPDF_GetPageHeightF($pg) * $dpi / 72));
            [$w, $h] = ImageSize::fit($w, $h, $maxWidth, $maxHeight); // rendered directly at the smaller size
            if ($w * $h > $this->maxPixels) {
                throw new EpskitException(sprintf('image of %d × %d pixels is too large', $w, $h));
            }
            // PHP holds the pixels (3 bytes), a BMP copy (3), GD's image (4) and the result: checked first
            ImageSize::ensureMemory($w * $h * 8, $w, $h);
            $bmp = $ffi->FPDFBitmap_CreateEx($w, $h, self::BITMAP_BGR, null, 0);
            if ($bmp === null) {
                throw new EpskitException('PDFium cannot allocate the image');
            }
            $ffi->FPDFBitmap_FillRect($bmp, 0, 0, $w, $h, 0xFFFFFFFF);

            // progressive rendering: PDFium pauses when the deadline has passed, and the page is abandoned
            $left = Limits::secondsLeft();
            $timeout = $this->timeout ?? max(1.0, min(60.0, $left === null ? 60.0 : $left - 2.0));
            $this->deadline = microtime(true) + $timeout;
            $pause = \FFI::addr($this->pause);
            $rendering = true;
            $status = $ffi->FPDF_RenderPageBitmap_Start($bmp, $pg, 0, 0, $w, $h, 0, self::RENDER_ANNOTATIONS, $pause);
            while ($status === self::RENDER_TOBECONTINUED) {
                if (microtime(true) > $this->deadline) {
                    throw new EpskitException(sprintf('PDFium did not finish the page in %.1f s', $timeout));
                }
                $status = $ffi->FPDF_RenderPage_Continue($pg, $pause);
            }
            if ($status === self::RENDER_FAILED) {
                throw new EpskitException('PDFium could not render page ' . $page);
            }
            $stride = $ffi->FPDFBitmap_GetStride($bmp);
            $pixels = \FFI::string($ffi->FPDFBitmap_GetBuffer($bmp), $stride * $h);
        } finally {
            if ($rendering) {
                $ffi->FPDF_RenderPage_Close($pg);
            }
            if ($bmp !== null) {
                $ffi->FPDFBitmap_Destroy($bmp);
            }
            if ($pg !== null) {
                $ffi->FPDF_ClosePage($pg);
            }
            if ($doc !== null) {
                $ffi->FPDF_CloseDocument($doc);
            }
        }
        $row = ($w * 3 + 3) & ~3;
        if ($stride !== $row) {
            $rows = [];
            for ($y = 0; $y < $h; $y++) {
                $rows[] = str_pad(substr($pixels, $y * $stride, $w * 3), $row, "\0");
            }
            $pixels = implode('', $rows);
        }

        return [$pixels, $w, $h];
    }

    /** Writes BGR rows (a top-down 24-bit BMP) as PNG or JPEG through GD. */
    private static function encode(string &$pixels, int $w, int $h, string $format, int $quality, float $sharpen): string
    {
        $bmp = 'BM' . pack('VvvV', 54 + strlen($pixels), 0, 0, 54)
            . pack('VVVvvVVVVVV', 40, $w, (-$h) & 0xFFFFFFFF, 1, 24, 0, strlen($pixels), 2835, 2835, 0, 0) . $pixels;
        $pixels = ''; // freed before GD allocates its own copy
        $im = @imagecreatefromstring($bmp);
        unset($bmp);
        if ($im === false) {
            throw new EpskitException('GD cannot read the rendered image');
        }
        ImageSize::sharpen($im, $sharpen);
        ob_start();
        $ok = $format === self::JPEG ? imagejpeg($im, null, max(1, min(100, $quality))) : imagepng($im, null, 6);
        $data = (string) ob_get_clean();
        if (!$ok) {
            throw new EpskitException('GD cannot write the image');
        }

        return $data;
    }
}
