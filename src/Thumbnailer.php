<?php

declare(strict_types=1);

namespace Epskit;

use Epskit\Render\ImageSize;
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
     * @param int|null $resolutionTag the resolution written into the image file (JFIF / pHYs), which layout
     *        programs use for the printed size; the pixels do not change. Default: $dpi
     * @param float $sharpen light sharpening after rendering, so thin lines stay clear in small images
     *        (see ImageSize::sharpen()); 0 turns it off
     * @param array<string, string|int|float|list<string>> $metadata XMP fields written into the image (see
     *        XmpMetadata::packet()), e.g. ['title' => …, 'copyright' => …]
     * @param bool $copyMetadata copy the source file's own XMP (title, author, dates, IDs…; without its
     *        thumbnails and history) into the image; $metadata is applied over it
     */
    public function fromFile(string $path, float $dpi = 160.0, string $format = PdfRenderer::PNG, int $quality = 90, int $page = 1,
        ?int $maxWidth = null, ?int $maxHeight = null, ?int $resolutionTag = null, float $sharpen = 0.2,
        array $metadata = [], bool $copyMetadata = false): Thumbnail
    {
        return Guard::run(function () use ($path, $dpi, $format, $quality, $page, $maxWidth, $maxHeight, $resolutionTag, $sharpen, $metadata, $copyMetadata): Thumbnail {
            $head = @file_get_contents($path, false, null, 0, 1024);
            if ($head === false) {
                throw new EpskitException('cannot read ' . $path);
            }
            if (self::isPdf($head)) {
                // PDF (and Illustrator 9+): PDFium reads the file itself, only what the page needs
                $t0 = microtime(true);
                $format = self::format($format);
                $image = ($this->renderer ??= Pdfium::renderer())->renderFile($path, $dpi, $format, $page, $quality, $maxWidth, $maxHeight, $sharpen);
                $image = ImageSize::tagResolution($image, $resolutionTag ?? (int) round($dpi));
                $image = self::withMetadata($image, $metadata, $copyMetadata ? static fn (): ?string => XmpMetadata::findInFile($path) : null);
                $size = @getimagesizefromstring($image);

                return new Thumbnail($image, $format, (int) ($size[0] ?? 0), (int) ($size[1] ?? 0), Thumbnail::SOURCE_PDF, null,
                    (int) round((microtime(true) - $t0) * 1000));
            }
            \Epskit\PostScript\Limits::ensureMemory((int) filesize($path) + (1 << 20), 'reading ' . basename($path));
            $data = @file_get_contents($path);
            if ($data === false) {
                throw new EpskitException('cannot read ' . $path);
            }

            return $this->make($data, $dpi, $format, $quality, $page, $maxWidth, $maxHeight, $resolutionTag, $sharpen, $metadata, $copyMetadata);
        });
    }

    /** @param string $format PdfRenderer::PNG or PdfRenderer::JPEG; see fromFile() */
    public function fromString(string $data, float $dpi = 160.0, string $format = PdfRenderer::PNG, int $quality = 90, int $page = 1,
        ?int $maxWidth = null, ?int $maxHeight = null, ?int $resolutionTag = null, float $sharpen = 0.2,
        array $metadata = [], bool $copyMetadata = false): Thumbnail
    {
        return Guard::run(function () use ($data, $dpi, $format, $quality, $page, $maxWidth, $maxHeight, $resolutionTag, $sharpen, $metadata, $copyMetadata): Thumbnail {
            return $this->make($data, $dpi, $format, $quality, $page, $maxWidth, $maxHeight, $resolutionTag, $sharpen, $metadata, $copyMetadata);
        });
    }

    private function make(string $data, float $dpi, string $format, int $quality, int $page, ?int $maxWidth, ?int $maxHeight, ?int $resolutionTag,
        float $sharpen, array $metadata = [], bool $copyMetadata = false): Thumbnail
    {
        $t0 = microtime(true);
        $format = self::format($format);
        $conversion = null;
        if (self::isPdf($data)) {
            $pdf = $data;
            $source = Thumbnail::SOURCE_PDF;
        } else {
            $conversion = ($this->converter ?? new EpsToPdf(grayGamma: 1.8))->convert(EpsFile::fromString($data));
            $painted = $conversion->counts['fill'] + $conversion->counts['stroke'] + $conversion->counts['image'] + $conversion->counts['shading'];
            if (!$conversion->complete && $painted === 0) {
                // a blank image would look like a valid thumbnail
                $f = $conversion->failure;
                throw new EpskitException(sprintf('nothing could be drawn: PostScript error %s in %s%s', $f['error'] ?? '?', $f['command'] ?? '?',
                    str_starts_with((string) ($f['command'] ?? ''), 'Adobe_')
                        ? ' (an Illustrator file without its PostScript procedures, e.g. the native format of Illustrator 3–6: save it as EPS or in a newer format)' : ''));
            }
            $pdf = $conversion->pdf;
            $source = Thumbnail::SOURCE_POSTSCRIPT;
            $page = 1;
        }
        $image = ($this->renderer ??= Pdfium::renderer())->render($pdf, $dpi, $format, $page, $quality, $maxWidth, $maxHeight, $sharpen);
        $image = ImageSize::tagResolution($image, $resolutionTag ?? (int) round($dpi));
        $image = self::withMetadata($image, $metadata, $copyMetadata
            ? static fn (): ?string => XmpMetadata::find($source === Thumbnail::SOURCE_PDF ? $data : EpsFile::fromString($data)->postScript()) : null);
        $size = @getimagesizefromstring($image);

        return new Thumbnail($image, $format, (int) ($size[0] ?? 0), (int) ($size[1] ?? 0), $source, $conversion,
            (int) round((microtime(true) - $t0) * 1000));
    }

    /**
     * @param array<string, mixed> $fields
     * @param \Closure(): ?string|null $source finds the source's own XMP packet, when it is to be copied
     */
    private static function withMetadata(string $image, array $fields, ?\Closure $source): string
    {
        if ($fields === [] && $source === null) {
            return $image;
        }
        $packet = XmpMetadata::packet($fields, $source !== null ? $source() : null);

        return $packet === null ? $image : ImageSize::embedXmp($image, $packet);
    }

    private static function format(string $format): string
    {
        $format = strtolower($format) === 'jpg' ? PdfRenderer::JPEG : strtolower($format);
        if ($format !== PdfRenderer::PNG && $format !== PdfRenderer::JPEG) {
            throw new EpskitException('unknown image format: ' . $format);
        }

        return $format;
    }

    /** PDF files (and Illustrator 9+ files) start with "%PDF-" within their first kilobyte. */
    public static function isPdf(string $data): bool
    {
        $p = strpos(substr($data, 0, 1024), '%PDF-');

        return $p !== false && !str_starts_with($data, "\xC5\xD0\xD3\xC6") && strpos(substr($data, 0, $p), '%!PS') === false;
    }
}
