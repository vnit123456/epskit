<?php

declare(strict_types=1);

namespace Epskit;

use Epskit\PostScript\FontResources;
use Epskit\PostScript\Limits;
use Epskit\Render\Pdfium;
use Epskit\Render\PdfRenderer;

/**
 * One-call entry point for the common tasks:
 *
 *   $epskit = new Epskit\Epskit();
 *   $epskit->convertThumbnail('artwork.eps', 'artwork.png');                        // EPS, PDF or .ai
 *   $epskit->convertThumbnail('artwork.ai', 'artwork_s.jpg', maxWidth: 200, maxHeight: 200);
 *   $epskit->convertPdf('artwork.eps', 'artwork.pdf');
 *
 * Inputs are file paths (or the files' contents). Everything needed is bundled: PDFium for Windows x64 and
 * Linux x64, CMaps for Japanese text; missing fonts are replaced by fonts of the computer.
 */
final class Epskit
{
    /** File types accepted by path (other types raise an EpskitException). */
    public const TYPES = ['eps', 'ai', 'pdf'];

    private ?Thumbnailer $thumbnailer = null;

    /**
     * @param PdfRenderer|null $renderer null: the bundled PDFium (Pdfium::renderer())
     * @param FontResources|null $fonts null: FontResources::default()
     */
    public function __construct(
        private readonly ?PdfRenderer $renderer = null,
        private readonly ?FontResources $fonts = null,
        private readonly Limits $limits = new Limits(),
    ) {
    }

    /**
     * Image of an EPS, PostScript, PDF or Illustrator (.ai) file, without Ghostscript.
     *
     * @param string $input file path, or the file's contents
     * @param string|null $output file to write (optional); its extension (.png, .jpg) chooses the format
     * @param float $dpi resolution (the size of the artwork at this resolution)
     * @param int|null $maxWidth / $maxHeight when given, the image is made smaller to fit (never larger)
     * @param string|null $format "png" or "jpeg" (default: from $output, else PNG)
     */
    public function convertThumbnail(string $input, ?string $output = null, float $dpi = 160.0, ?int $maxWidth = null,
        ?int $maxHeight = null, ?string $format = null, int $quality = 90, int $page = 1): Thumbnail
    {
        $format ??= $output !== null && preg_match('/\.jpe?g$/i', $output) === 1 ? PdfRenderer::JPEG : PdfRenderer::PNG;
        $this->thumbnailer ??= new Thumbnailer($this->renderer ?? Pdfium::renderer(),
            new EpsToPdf($this->limits, $this->fonts, 1.8));
        $thumb = $this->thumbnailer->fromString(self::read($input), $dpi, $format, $quality, $page, $maxWidth, $maxHeight);
        if ($output !== null) {
            $thumb->save($output);
        }

        return $thumb;
    }

    /**
     * PDF of an EPS or PostScript file (a PDF input is returned as it is).
     *
     * @param string $input file path, or the file's contents
     * @param string|null $output file to write (optional)
     */
    public function convertPdf(string $input, ?string $output = null): PdfResult
    {
        $data = self::read($input);
        $result = Thumbnailer::isPdf($data)
            ? new PdfResult($data, true, null, [], [], 0)
            : (new EpsToPdf($this->limits, $this->fonts))->convert(EpsFile::fromString($data));
        if ($output !== null && file_put_contents($output, $result->pdf) === false) {
            throw new EpskitException('cannot write ' . $output);
        }

        return $result;
    }

    /**
     * The bytes of a file given by path, or the argument itself when it already is file contents (PDF or
     * PostScript). Only .eps, .ai and .pdf files are accepted, and their contents must match: .pdf is a PDF,
     * .eps is PostScript, .ai is either (Illustrator 9+ files are PDF, older ones PostScript).
     */
    private static function read(string $input): string
    {
        if (self::isPdf($input) || self::isPostScript($input)) {
            return $input;
        }
        $ext = strtolower(pathinfo($input, PATHINFO_EXTENSION));
        if (!in_array($ext, self::TYPES, true)) {
            throw new EpskitException(sprintf('unsupported file type %s: only .eps, .ai and .pdf files are supported (%s)',
                $ext === '' ? '(no extension)' : '.' . $ext, basename($input)));
        }
        if (!is_file($input)) {
            throw new EpskitException('file not found: ' . $input);
        }
        $data = @file_get_contents($input);
        if ($data === false) {
            throw new EpskitException('cannot read ' . $input);
        }
        $ok = match ($ext) {
            'pdf' => self::isPdf($data),
            'eps' => self::isPostScript($data),
            default => self::isPdf($data) || self::isPostScript($data),
        };
        if (!$ok) {
            throw new EpskitException(sprintf('not a valid .%s file: %s', $ext, basename($input)));
        }

        return $data;
    }

    private static function isPdf(string $data): bool
    {
        return Thumbnailer::isPdf($data);
    }

    /** DOS EPS binary header, or a PostScript header within the first kilobyte. */
    private static function isPostScript(string $data): bool
    {
        return str_starts_with($data, "\xC5\xD0\xD3\xC6") || (!Thumbnailer::isPdf($data) && str_contains(substr($data, 0, 1024), '%!PS'));
    }
}
