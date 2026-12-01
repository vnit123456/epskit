<?php

declare(strict_types=1);

namespace Epskit;

use Epskit\Render\Pdfium;
use Epskit\Render\PdfRenderer;

/**
 * Makes PNG / JPEG images of EPS, PostScript, PDF and Illustrator (.ai) files, without Ghostscript:
 *
 *  - PDF, and Illustrator 9+ files (which are PDF files), are rendered by PDFium;
 *  - EPS, PostScript and Illustrator 3–8 files are converted to PDF by EpsToPdf, then rendered by PDFium.
 *
 *   $thumb = (new Thumbnailer())->fromFile('artwork.eps', dpi: 160, format: 'jpeg');
 *   $thumb->save('artwork.jpg');
 *   $small = (new Thumbnailer())->fromFile('artwork.ai', maxWidth: 200, maxHeight: 200); // fits in 200 × 200
 *
 * The image covers the page (PDF) or the bounding box (EPS) at the given resolution, on white.
 */
final class Thumbnailer
{
    /**
     * @param PdfRenderer|null $renderer null: Pdfium::renderer() (found on first use)
     * @param EpsToPdf|null $converter null: an EpsToPdf with the bundled CMaps, substitute fonts of the computer
     *        and grey written with the gamma 1.8 display curve (PDFium maps grey linearly; Adobe applications and
     *        Ghostscript show it lighter)
     */
    public function __construct(private ?PdfRenderer $renderer = null, private readonly ?EpsToPdf $converter = null)
    {
    }

    /**
     * @param string $format PdfRenderer::PNG or PdfRenderer::JPEG
     * @param int|null $maxWidth if the image would be wider, its resolution is lowered to fit (never raised)
     * @param int|null $maxHeight the same for the height (e.g. 400 × 400 for a small thumbnail)
     */
    public function fromFile(string $path, float $dpi = 160.0, string $format = PdfRenderer::PNG, int $quality = 90, int $page = 1,
        ?int $maxWidth = null, ?int $maxHeight = null): Thumbnail
    {
        $data = @file_get_contents($path);
        if ($data === false) {
            throw new EpskitException('cannot read ' . $path);
        }

        return $this->fromString($data, $dpi, $format, $quality, $page, $maxWidth, $maxHeight);
    }

    /** @param string $format PdfRenderer::PNG or PdfRenderer::JPEG; see fromFile() */
    public function fromString(string $data, float $dpi = 160.0, string $format = PdfRenderer::PNG, int $quality = 90, int $page = 1,
        ?int $maxWidth = null, ?int $maxHeight = null): Thumbnail
    {
        $t0 = microtime(true);
        $format = strtolower($format) === 'jpg' ? PdfRenderer::JPEG : strtolower($format);
        if ($format !== PdfRenderer::PNG && $format !== PdfRenderer::JPEG) {
            throw new EpskitException('unknown image format: ' . $format);
        }
        $conversion = null;
        if (self::isPdf($data)) {
            $pdf = $data;
            $source = Thumbnail::SOURCE_PDF;
        } else {
            $conversion = ($this->converter ?? new EpsToPdf(grayGamma: 1.8))->convert(EpsFile::fromString($data));
            $pdf = $conversion->pdf;
            $source = Thumbnail::SOURCE_POSTSCRIPT;
            $page = 1;
        }
        $image = ($this->renderer ??= Pdfium::renderer())->render($pdf, $dpi, $format, $page, $quality, $maxWidth, $maxHeight);
        $size = @getimagesizefromstring($image);

        return new Thumbnail($image, $format, (int) ($size[0] ?? 0), (int) ($size[1] ?? 0), $source, $conversion,
            (int) round((microtime(true) - $t0) * 1000));
    }

    /** PDF files (and Illustrator 9+ files) start with "%PDF-" within their first kilobyte. */
    public static function isPdf(string $data): bool
    {
        $p = strpos(substr($data, 0, 1024), '%PDF-');

        return $p !== false && !str_starts_with($data, "\xC5\xD0\xD3\xC6") && strpos(substr($data, 0, $p), '%!PS') === false;
    }
}
