<?php

declare(strict_types=1);

namespace Epskit\Tests;

use Epskit\Epskit;
use Epskit\EpskitException;
use Epskit\Render\PdfRenderer;
use Epskit\Thumbnail;

/** The one-call entry point. */
final class EpskitTest extends TestCase
{
    private const EPS = "%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 72 36\n%%EndComments\n0 0 1 setrgbcolor 0 0 72 36 rectfill\n%%EOF\n";

    public function testConvertThumbnailAndPdf(): void
    {
        $renderer = new class () implements PdfRenderer {
            /** @var list<array> */
            public array $calls = [];

            public function render(string $pdf, float $dpi = 160.0, string $format = self::PNG, int $page = 1, int $quality = 90,
                ?int $maxWidth = null, ?int $maxHeight = null, float $sharpen = 0.0): string
            {
                $this->calls[] = [substr($pdf, 0, 5), $dpi, $format, $maxWidth, $maxHeight];

                return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC');
            }

            public function renderFile(string $path, float $dpi = 160.0, string $format = self::PNG, int $page = 1, int $quality = 90,
                ?int $maxWidth = null, ?int $maxHeight = null, float $sharpen = 0.0): string
            {
                return $this->render('%PDF-file:' . $path, $dpi, $format, $page, $quality, $maxWidth, $maxHeight);
            }
        };
        $dir = sys_get_temp_dir() . '/epskit-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            file_put_contents("$dir/in.eps", self::EPS);
            $epskit = new Epskit($renderer);

            $thumb = $epskit->convertThumbnail("$dir/in.eps", "$dir/out_s.jpg", maxWidth: 200, maxHeight: 200);
            $this->assertSame(['%PDF-', 160.0, 'jpeg', 200, 200], $renderer->calls[0], 'EPS → PDF → renderer, JPEG from the extension');
            $this->assertTrue(is_file("$dir/out_s.jpg") && $thumb->source === Thumbnail::SOURCE_POSTSCRIPT, 'file written');

            $epskit->convertThumbnail(self::EPS, dpi: 72);
            $this->assertSame(['%PDF-', 72.0, 'png'], array_slice($renderer->calls[1], 0, 3), 'contents instead of a path; PNG by default');

            $result = $epskit->convertPdf("$dir/in.eps", "$dir/out.pdf");
            $this->assertTrue($result->complete && str_starts_with((string) file_get_contents("$dir/out.pdf"), '%PDF-'), 'PDF written');
            $this->assertTrue(str_contains($result->pdf, "0 0 1 rg\n"), 'colors kept as they are (no display curve)');
            $this->assertSame($result->pdf, $epskit->convertPdf($result->pdf)->pdf, 'a PDF is returned unchanged');

            $this->assertThrows(EpskitException::class, static fn () => $epskit->convertThumbnail("$dir/missing.eps"), 'file not found');

            // only .eps, .ai and .pdf, with matching contents
            foreach (['in.ps', 'in.jpg', 'in'] as $name) {
                file_put_contents("$dir/$name", self::EPS);
                $this->assertThrows(EpskitException::class, static fn () => $epskit->convertThumbnail("$dir/$name"), 'unsupported file type');
            }
            file_put_contents("$dir/wrong.pdf", self::EPS);
            $this->assertThrows(EpskitException::class, static fn () => $epskit->convertThumbnail("$dir/wrong.pdf"), 'not a valid .pdf file');
            file_put_contents("$dir/wrong.eps", "\x89PNG not an EPS");
            $this->assertThrows(EpskitException::class, static fn () => $epskit->convertPdf("$dir/wrong.eps"), 'not a valid .eps file');
            file_put_contents("$dir/NEW.AI", $result->pdf);
            $this->assertSame(Thumbnail::SOURCE_PDF, $epskit->convertThumbnail("$dir/NEW.AI")->source, 'Illustrator 9+ (PDF), upper-case extension');
            file_put_contents("$dir/old.ai", self::EPS);
            $this->assertSame(Thumbnail::SOURCE_POSTSCRIPT, $epskit->convertThumbnail("$dir/old.ai")->source, 'Illustrator 3–8 (PostScript)');
        } finally {
            foreach (glob("$dir/*") ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }
}
