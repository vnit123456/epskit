<?php

declare(strict_types=1);

namespace Epskit\Tests;

use Epskit\EpskitException;
use Epskit\Render\ImageSize;
use Epskit\Render\Pdfium;
use Epskit\Render\PdfiumCli;
use Epskit\Render\PdfiumFfi;
use Epskit\Render\PdfRenderer;
use Epskit\Thumbnail;
use Epskit\Thumbnailer;

/** Thumbnailer routing, the PDFium locator, and (when PDFium is installed here) real renders. */
final class ThumbnailerTest extends TestCase
{
    private const EPS = "%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 72 36\n%%EndComments\n1 0 0 setrgbcolor 0 0 72 36 rectfill\n%%EOF\n";

    /** A renderer that records what it is given and returns a 1 × 1 PNG. */
    private static function stub(): PdfRenderer
    {
        return new class () implements PdfRenderer {
            /** @var list<array> */
            public array $calls = [];

            public function render(string $pdf, float $dpi = 160.0, string $format = self::PNG, int $page = 1, int $quality = 90,
                ?int $maxWidth = null, ?int $maxHeight = null): string
            {
                $this->calls[] = [$pdf, $dpi, $format, $page, $quality, $maxWidth, $maxHeight];

                return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC');
            }
        };
    }

    /** The bundled PDFium (or EPSKIT_PDFIUM), or null on a platform without a bundled build. */
    private static function renderer(): ?PdfRenderer
    {
        try {
            return Pdfium::renderer();
        } catch (EpskitException) {
            return null;
        }
    }

    public function testRouting(): void
    {
        $stub = self::stub();
        $t = new Thumbnailer($stub);
        $thumb = $t->fromString(self::EPS, 144, 'jpg', 80, 3, maxWidth: 50);
        [$pdf, $dpi, $format, $page, $quality, $maxWidth, $maxHeight] = $stub->calls[0];
        $this->assertSame([50, null], [$maxWidth, $maxHeight], 'size limit passed to the renderer');
        $this->assertTrue(str_starts_with($pdf, '%PDF-') && str_contains($pdf, '/MediaBox [0 0 72 36]'), 'EPS converted to PDF first');
        $this->assertSame([144.0, 'jpeg', 1, 80], [$dpi, $format, $page, $quality], 'jpg means JPEG; an EPS has one page');
        $this->assertSame([Thumbnail::SOURCE_POSTSCRIPT, 1, 1], [$thumb->source, $thumb->width, $thumb->height]);
        $this->assertTrue($thumb->conversion !== null && $thumb->conversion->complete);

        $input = "%PDF-1.7\n% a PDF or an Illustrator 9+ file\n";
        $thumb = $t->fromString($input, page: 2);
        $this->assertSame([$input, 2], [$stub->calls[1][0], $stub->calls[1][3]], 'PDF passed through unchanged');
        $this->assertSame(Thumbnail::SOURCE_PDF, $thumb->source);
        $this->assertNull($thumb->conversion);

        $this->assertThrows(EpskitException::class, static fn () => $t->fromString(self::EPS, format: 'gif'));
        $this->assertTrue(!Thumbnailer::isPdf("%!PS-Adobe-3.0\n% embeds %PDF-1.4 somewhere\n"), 'PostScript mentioning %PDF');
    }

    public function testFit(): void
    {
        $this->assertSame([200, 100], ImageSize::fit(400, 200, 200, 200), 'scaled down to the box');
        $this->assertSame([100, 200], ImageSize::fit(200, 400, 200, 200));
        $this->assertSame([400, 200], ImageSize::fit(400, 200, 1000, 1000), 'never enlarged');
        $this->assertSame([300, 150], ImageSize::fit(400, 200, 300, null), 'width only');
        $this->assertSame([50, 1], ImageSize::fit(1000, 10, 50, null), 'at least one pixel');
        $this->requireGd();
        $im = imagecreatetruecolor(40, 20);
        ob_start();
        imagepng($im);
        $png = (string) ob_get_clean();
        $this->assertSame([10, 5], array_slice(getimagesizefromstring(ImageSize::shrink($png, 'png', 90, 10, 10)) ?: [], 0, 2));
        $this->assertSame($png, ImageSize::shrink($png, 'png', 90, 100, 100), 'unchanged when it fits');
    }

    public function testLocator(): void
    {
        $this->assertTrue(preg_match('/^(win|linux|linux-musl|mac)-(x64|arm64|x86)$/', Pdfium::platform()) === 1, Pdfium::platform());
        $dir = sys_get_temp_dir() . '/epskit-pdfium-' . bin2hex(random_bytes(4));
        $exe = PHP_OS_FAMILY === 'Windows' ? 'pdfium.exe' : 'pdfium';
        mkdir($dir . '/' . Pdfium::platform() . '/bin', 0777, true);
        try {
            file_put_contents($dir . '/' . Pdfium::platform() . '/bin/' . $exe, 'stub');
            $r = Pdfium::renderer($dir);
            $this->assertTrue($r instanceof PdfiumCli && str_ends_with($r->executable, '/bin/' . $exe), 'platform folder with the program');
            $this->assertThrows(EpskitException::class, static fn () => Pdfium::renderer($dir . '/none'), 'PDFium not found');
            if (in_array(Pdfium::platform(), ['win-x64', 'linux-x64'], true)) {
                $this->assertTrue(is_file(Pdfium::BUNDLED . '/' . Pdfium::platform() . '/bin/' . $exe), 'bundled program');
                $this->assertTrue(is_file(Pdfium::BUNDLED . '/licenses/pdfium.txt'), 'bundled licenses');
            }
        } finally {
            @unlink($dir . '/' . Pdfium::platform() . '/bin/' . $exe);
            @rmdir($dir . '/' . Pdfium::platform() . '/bin');
            @rmdir($dir . '/' . Pdfium::platform());
            @rmdir($dir);
        }
    }

    public function testRendersWithPdfium(): void
    {
        $renderer = self::renderer();
        if ($renderer === null) {
            $this->skip('no bundled PDFium for ' . Pdfium::platform() . ' (set EPSKIT_PDFIUM)');
        }
        $this->requireGd();
        $thumb = (new Thumbnailer($renderer))->fromString(self::EPS, 144);
        $this->assertSame([144, 72], [$thumb->width, $thumb->height], '72 × 36 pt at 144 dpi');
        $small = (new Thumbnailer($renderer))->fromString(self::EPS, 144, maxWidth: 100, maxHeight: 100);
        $this->assertSame([100, 50], [$small->width, $small->height], 'fitted in 100 × 100');
        $im = imagecreatefromstring($thumb->image);
        $this->assertSame(0xFF0000, imagecolorat($im, 72, 36) & 0xFFFFFF, 'red square');
    }

    public function testFfiAndProgramAgree(): void
    {
        $renderer = self::renderer();
        if ($renderer === null || !PdfiumFfi::ffiEnabled()) {
            $this->skip('needs PDFium and FFI (php -d extension=ffi -d ffi.enable=1)');
        }
        $this->requireGd();
        $this->assertTrue($renderer instanceof PdfiumFfi, 'FFI preferred when enabled');
        $png = (new Thumbnailer($renderer))->fromString(self::EPS, 72)->image;
        $this->assertSame([72, 36], array_slice(getimagesizefromstring($png) ?: [], 0, 2));
        $this->assertThrows(EpskitException::class, static fn () => $renderer->render('not a pdf'), 'not a PDF');
    }
}
