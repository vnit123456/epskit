<?php

declare(strict_types=1);

namespace Epskit\Render;

use Epskit\EpskitException;

/**
 * Renders PDF pages with the PDFium library (pdfium.dll / libpdfium.so / libpdfium.dylib) called through
 * PHP's FFI extension, inside the PHP process. Needs ext-ffi enabled (ffi.enable=true, or "preload" on the
 * command line) and ext-gd for writing PNG / JPEG.
 *
 * The document is passed from memory, so file names (e.g. Japanese ones) do not matter. PDFium is not
 * thread-safe: in thread-safe PHP builds renders are serialised with a lock file.
 */
final class PdfiumFfi implements PdfRenderer
{
    private const CDEF = '
        typedef void* FPDF_DOCUMENT;
        typedef void* FPDF_PAGE;
        typedef void* FPDF_BITMAP;
        void FPDF_InitLibrary(void);
        FPDF_DOCUMENT FPDF_LoadMemDocument(const void* data_buf, int size, const char* password);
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
        void FPDF_RenderPageBitmap(FPDF_BITMAP bitmap, FPDF_PAGE page, int start_x, int start_y, int size_x, int size_y, int rotate, int flags);
    ';
    private const BITMAP_BGR = 2;
    private const RENDER_ANNOTATIONS = 0x01;
    private const ERRORS = [1 => 'unknown error', 2 => 'file not found or could not be opened', 3 => 'not a PDF or corrupted',
        4 => 'password required', 5 => 'unsupported security scheme', 6 => 'page not found'];

    /** @var array<string, \FFI> one initialised library per path */
    private static array $libraries = [];

    private \FFI $ffi;

    /**
     * @param string $library path of pdfium.dll / libpdfium.so / libpdfium.dylib
     * @param int $maxPixels largest image rendered (width × height)
     */
    public function __construct(public readonly string $library, private readonly int $maxPixels = 100_000_000)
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
        ?int $maxWidth = null, ?int $maxHeight = null): string
    {
        $lock = ZEND_THREAD_SAFE ? fopen(sys_get_temp_dir() . '/epskit-pdfium.lock', 'c') : false;
        if ($lock !== false) {
            flock($lock, LOCK_EX);
        }
        try {
            [$pixels, $w, $h] = $this->bitmap($pdf, $dpi, $page, $maxWidth, $maxHeight);
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }

        return self::encode($pixels, $w, $h, $format, $quality);
    }

    /** @return array{string, int, int} 24-bit BGR rows padded to 4 bytes, width, height */
    private function bitmap(string $pdf, float $dpi, int $page, ?int $maxWidth, ?int $maxHeight): array
    {
        $ffi = $this->ffi;
        $size = strlen($pdf);
        if ($size === 0) {
            throw new EpskitException('empty PDF');
        }
        $buf = $ffi->new("char[$size]", false);
        \FFI::memcpy($buf, $pdf, $size);
        $doc = null;
        $pg = null;
        $bmp = null;
        try {
            $doc = $ffi->FPDF_LoadMemDocument($buf, $size, null);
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
            $bmp = $ffi->FPDFBitmap_CreateEx($w, $h, self::BITMAP_BGR, null, 0);
            if ($bmp === null) {
                throw new EpskitException('PDFium cannot allocate the image');
            }
            $ffi->FPDFBitmap_FillRect($bmp, 0, 0, $w, $h, 0xFFFFFFFF);
            $ffi->FPDF_RenderPageBitmap($bmp, $pg, 0, 0, $w, $h, 0, self::RENDER_ANNOTATIONS);
            $stride = $ffi->FPDFBitmap_GetStride($bmp);
            $pixels = \FFI::string($ffi->FPDFBitmap_GetBuffer($bmp), $stride * $h);
        } finally {
            if ($bmp !== null) {
                $ffi->FPDFBitmap_Destroy($bmp);
            }
            if ($pg !== null) {
                $ffi->FPDF_ClosePage($pg);
            }
            if ($doc !== null) {
                $ffi->FPDF_CloseDocument($doc);
            }
            \FFI::free($buf);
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
    private static function encode(string $pixels, int $w, int $h, string $format, int $quality): string
    {
        $bmp = 'BM' . pack('VvvV', 54 + strlen($pixels), 0, 0, 54)
            . pack('VVVvvVVVVVV', 40, $w, (-$h) & 0xFFFFFFFF, 1, 24, 0, strlen($pixels), 2835, 2835, 0, 0) . $pixels;
        $im = @imagecreatefromstring($bmp);
        if ($im === false) {
            throw new EpskitException('GD cannot read the rendered image');
        }
        ob_start();
        $ok = $format === self::JPEG ? imagejpeg($im, null, max(1, min(100, $quality))) : imagepng($im, null, 6);
        $data = (string) ob_get_clean();
        if (!$ok) {
            throw new EpskitException('GD cannot write the image');
        }

        return $data;
    }
}
