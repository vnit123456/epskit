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
                ?int $maxWidth = null, ?int $maxHeight = null, float $sharpen = 0.0): string
            {
                $this->calls[] = [$pdf, $dpi, $format, $page, $quality, $maxWidth, $maxHeight, $sharpen];

                return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC');
            }

            public function renderFile(string $path, float $dpi = 160.0, string $format = self::PNG, int $page = 1, int $quality = 90,
                ?int $maxWidth = null, ?int $maxHeight = null, float $sharpen = 0.0): string
            {
                return $this->render('%PDF-file:' . $path, $dpi, $format, $page, $quality, $maxWidth, $maxHeight, $sharpen);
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
        $this->assertSame(0.2, $stub->calls[0][7], 'light sharpening by default');
        $t->fromString(self::EPS, sharpen: 0.0);
        $this->assertSame(0.0, $stub->calls[1][7], 'sharpening off');
        array_splice($stub->calls, 1);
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

    public function testNothingDrawnIsAnError(): void
    {
        $t = new Thumbnailer(self::stub());
        // an Illustrator 3–8 native file: its procedures are not in the file, so nothing can be drawn
        $ai = "%!PS-Adobe-3.0\n%%BoundingBox: 0 0 10 10\n%%EndComments\nAdobe_packedarray /initialize get exec\n0 0 10 10 rectfill\n%%EOF\n";
        try {
            $t->fromString($ai);
            $this->assertTrue(false, 'no blank thumbnail');
        } catch (EpskitException $e) {
            $this->assertTrue(str_contains($e->getMessage(), 'nothing could be drawn') && str_contains($e->getMessage(), 'Adobe_packedarray'), $e->getMessage());
        }
        // an error after something was drawn still gives the image of what was drawn
        $thumb = $t->fromString("%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 10 10\n%%EndComments\n0 0 10 10 rectfill nosuchcommand\n%%EOF\n");
        $this->assertTrue($thumb->conversion !== null && !$thumb->conversion->complete);
        $this->assertSame(['not complete: PostScript error undefined in nosuchcommand'], $thumb->warnings(), 'the stop is reported');
    }

    public function testSharpen(): void
    {
        $this->requireGd();
        // a grey line one pixel wide on white: sharpening darkens it and keeps the white around it white
        $line = static function (): \GdImage {
            $im = imagecreatetruecolor(9, 9);
            imagefill($im, 0, 0, 0xFFFFFF);
            imageline($im, 4, 0, 4, 8, 0x808080);

            return $im;
        };
        $im = $line();
        ImageSize::sharpen($im, 0.2);
        $this->assertTrue((imagecolorat($im, 4, 4) & 0xFF) < 0x80 - 30, 'line darker: ' . dechex(imagecolorat($im, 4, 4)));
        $this->assertSame(0xFFFFFF, imagecolorat($im, 2, 4), 'background unchanged');
        $im = $line();
        ImageSize::sharpen($im, 0.0);
        $this->assertSame(0x808080, imagecolorat($im, 4, 4), 'amount 0: unchanged');

        // the program's result is sharpened through GD and written in the requested format
        $png = (function () use ($line): string { ob_start(); imagepng($line()); return (string) ob_get_clean(); })();
        $jpeg = ImageSize::shrink($png, 'jpeg', 95, null, null, 0.2);
        $this->assertSame(IMAGETYPE_JPEG, getimagesizefromstring($jpeg)[2] ?? null, 'converted to JPEG');
        $this->assertSame($png, ImageSize::shrink($png, 'png', 90, null, null), 'nothing to do: unchanged');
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

    /** The resolution declared by a JPEG (JFIF) or PNG (pHYs, rounded to dpi), or null. */
    private static function declaredDpi(string $image): ?int
    {
        if (str_starts_with($image, "\xFF\xD8")) {
            $p = strpos($image, "JFIF\0");

            return $p === false || ord($image[$p + 7]) !== 1 ? null : unpack('n', $image, $p + 8)[1];
        }
        $p = strpos($image, 'pHYs');

        return $p === false ? null : (int) round(unpack('N', $image, $p + 4)[1] * 0.0254);
    }

    public function testResolutionTag(): void
    {
        $this->requireGd();
        $im = imagecreatetruecolor(8, 4);
        ob_start();
        imagejpeg($im);
        $jpeg = (string) ob_get_clean();
        ob_start();
        imagepng($im);
        $png = (string) ob_get_clean();
        $p = strpos($jpeg, "JFIF\0");
        $bareJpeg = "\xFF\xD8" . substr($jpeg, $p - 4 + 2 + unpack('n', $jpeg, $p - 2)[1]); // without the APP0 segment
        $barePng = (new \ReflectionClass(\Epskit\Image\PngWriter::class))->getMethod('write')->invoke(null, new \Epskit\Image\Raster(2, 2, 'gray', "\0\0\0\0"));
        foreach (['JPEG with JFIF' => $jpeg, 'JPEG without JFIF' => $bareJpeg, 'PNG with pHYs' => $png, 'PNG' => $barePng] as $label => $image) {
            $tagged = ImageSize::tagResolution($image, 72);
            $this->assertSame(72, self::declaredDpi($tagged), $label);
            $this->assertSame(getimagesizefromstring($image)[0] ?? null, getimagesizefromstring($tagged)[0] ?? null, $label . ' still readable');
            $this->assertTrue(@imagecreatefromstring($tagged) !== false, $label . ' decodes');
        }

        $epskit = new \Epskit\Epskit(self::stub());
        $this->assertSame(160, self::declaredDpi($epskit->convertThumbnail(self::EPS)->image), 'default: the rendering dpi');
        $this->assertSame(72, self::declaredDpi($epskit->convertThumbnail(self::EPS, resolutionTag: 72)->image), 'as the CMS wrote it');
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

    /** A two-page PDF: 72 × 36 pt (red), then 36 × 72 pt (blue). */
    private static function twoPages(): string
    {
        $objs = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R 5 0 R] /Count 2 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 72 36] /Contents 4 0 R >>', "<< /Length 23 >>\nstream\n1 0 0 rg 0 0 72 36 re f\nendstream",
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 36 72] /Contents 6 0 R >>', "<< /Length 23 >>\nstream\n0 0 1 rg 0 0 36 72 re f\nendstream"];
        $pdf = "%PDF-1.7\n";
        $offsets = [];
        foreach ($objs as $i => $o) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n$o\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $pdf .= sprintf("%010d 00000 n \n", $o);
        }

        return $pdf . 'trailer << /Size ' . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }

    public function testPdfFilesPagesAndNames(): void
    {
        $renderer = self::renderer();
        if ($renderer === null) {
            $this->skip('no bundled PDFium for ' . Pdfium::platform());
        }
        $this->requireGd();
        $dir = sys_get_temp_dir() . '/epskit-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            // Japanese name, and a name that looks like a program option
            foreach (["$dir/テスト資料.pdf", "$dir/-p.pdf"] as $path) {
                file_put_contents($path, self::twoPages());
                $epskit = new \Epskit\Epskit($renderer);
                $thumb = $epskit->convertThumbnail($path, null, 144, page: 2);
                $this->assertSame([72, 144], [$thumb->width, $thumb->height], basename($path) . ': page 2 read from the file');
                $this->assertSame(0x0000FF, imagecolorat(imagecreatefromstring($thumb->image), 36, 72) & 0xFFFFFF, 'blue page');
                $this->assertThrows(EpskitException::class, static fn () => $epskit->convertThumbnail($path, page: 3), 'page');
            }
        } finally {
            foreach (glob("$dir/*") ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    public function testRenderTimeLimit(): void
    {
        if (self::renderer() === null || !PdfiumFfi::ffiEnabled()) {
            $this->skip('needs PDFium and FFI');
        }
        $eps = "%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 500 500\n0 1 4999 { dup 100 mod 5 mul exch 50 idiv 5 mul 4 4 rectfill } for\n";
        $pdf = (new \Epskit\EpsToPdf())->convert(\Epskit\EpsFile::fromString($eps))->pdf;
        $lib = (new \ReflectionProperty(PdfiumFfi::class, 'library'))->getValue(self::renderer());
        $slow = new PdfiumFfi($lib, timeout: 0.0);
        $this->assertThrows(EpskitException::class, static fn () => $slow->render($pdf, 300), 'did not finish');
        $this->assertTrue(strlen((new PdfiumFfi($lib))->render($pdf, 72)) > 0, 'the library still works afterwards');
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

        // 127.86 pt at 160 dpi is 284.1 px: both give 284 rows (the program alone would round up to 285 and
        // stretch the page, moving the thin line onto two pixels), and the same pixels
        $eps = "%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 126 128\n%%HiResBoundingBox: 0 0 125.025 127.8589\n%%EndComments\n"
            . "0.3 setlinewidth 10 100 moveto 110 100 lineto stroke\n%%EOF\n";
        $pdf = (new \Epskit\EpsToPdf())->convert(\Epskit\EpsFile::fromString($eps))->pdf;
        $cli = Pdfium::renderer(program: true);
        $this->assertTrue($cli instanceof PdfiumCli);
        $a = imagecreatefromstring($renderer->render($pdf));
        $b = imagecreatefromstring($cli->render($pdf));
        $this->assertSame([278, 284], [imagesx($a), imagesy($a)]);
        $this->assertSame([278, 284], [imagesx($b), imagesy($b)], 'program: exact size');
        $column = static fn ($im): array => array_map(static fn (int $y): int => imagecolorat($im, 100, $y) & 0xFF, range(55, 70));
        $this->assertSame($column($a), $column($b), 'same rendering');
        $this->assertSame([139, 142], [imagesx(imagecreatefromstring($cli->render($pdf, maxWidth: 139))), imagesy(imagecreatefromstring($cli->render($pdf, maxWidth: 139)))]);
    }
}
