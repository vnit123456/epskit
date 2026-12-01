<?php

declare(strict_types=1);

namespace Epskit\Tests;

use Epskit\EpsFile;
use Epskit\EpsToPdf;

/** Images in the PDF output: XObjects, placement, data layout, masks and color spaces. */
final class PdfImageTest extends TestCase
{
    /** @var array<string, string>|null */
    private static ?array $samples = null;

    /** @return array{string, list<array{int, string, string}>} PDF, and image XObjects [id, dict, data] */
    private static function convert(string $name): array
    {
        self::$samples ??= Fixtures::imageSamples();
        $r = (new EpsToPdf())->convert(EpsFile::fromString(self::$samples[$name]));
        preg_match_all('/(?:^|\n)(\d+) 0 obj\n<< ([^\n]*?\/Subtype \/Image[^\n]*?)>>\nstream\n/', $r->pdf, $m, PREG_SET_ORDER);
        $images = [];
        foreach ($m as $x) {
            $images[] = [(int) $x[1], $x[2], Fixtures::pdfStream($r->pdf, (int) $x[1])];
        }

        return [$r->pdf, $images];
    }

    public function testGrayImagePlacementAndData(): void
    {
        [$pdf, $images] = self::convert('gray8');
        $this->assertSame(1, count($images));
        [$id, $dict, $data] = $images[0];
        $this->assertTrue(str_contains($dict, '/Width 16 /Height 16') && str_contains($dict, '/ColorSpace /DeviceGray /BitsPerComponent 8'), $dict);
        $this->assertSame(256, strlen($data));
        $this->assertSame([0, 16, 32], [ord($data[0]), ord($data[1]), ord($data[2])]);
        $this->assertTrue(str_contains(Fixtures::pdfStream($pdf), "q\n80 0 0 80 10 10 cm\n/Im$id Do\nQ\n"), 'unit square mapped by the image matrix and CTM');
        $this->assertTrue(str_contains($pdf, "/XObject << /Im$id $id 0 R >>"), 'resource');
    }

    public function testSeparateSourcesAreInterleaved(): void
    {
        [, $multi] = self::convert('rgb-multi');
        [, $single] = self::convert('rgb-single');
        $this->assertSame(768, strlen($multi[0][2]));
        $this->assertSame(bin2hex($single[0][2]), bin2hex($multi[0][2]));
        $this->assertSame([16, 0, 128], [ord($multi[0][2][3]), ord($multi[0][2][4]), ord($multi[0][2][5])]);
    }

    public function testImageMasksFollowPolarity(): void
    {
        [$pdf, $images] = self::convert('imagemask');
        $this->assertSame(2, count($images));
        $this->assertTrue(str_contains($images[0][1], '/ImageMask true') && str_contains($images[0][1], '/Decode [1 0]'), 'polarity true paints the 1 bits');
        $this->assertTrue(str_contains($images[1][1], '/Decode [0 1]'), 'polarity false paints the 0 bits');
        $this->assertTrue(str_contains(Fixtures::pdfStream($pdf), "q\n0.8 0 0 rg\n"), 'mask painted in the current color');
    }

    public function testJpegIsCopied(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->skip('GD needed to build the JPEG sample');
        }
        [, $images] = self::convert('jpeg');
        $this->assertTrue(str_contains($images[0][1], '/Filter /DCTDecode') && str_contains($images[0][1], '/Width 32 /Height 32'), $images[0][1]);
        $this->assertSame("\xFF\xD8", substr($images[0][2], 0, 2));
    }

    public function testMasksAndColorSpaces(): void
    {
        [$pdf, $images] = self::convert('masked-type3');
        $this->assertSame(2, count($images), 'stencil mask and image');
        $this->assertTrue(preg_match('/\/Mask (\d+) 0 R/', $images[1][1], $m) === 1 && str_contains(Fixtures::pdfObject($pdf, (int) $m[1]), '/ImageMask true'), 'explicit mask');

        [, $images] = self::convert('colorkey');
        $this->assertTrue(str_contains($images[0][1], '/Mask [255 255 255 255 255 255]'), 'color key mask: ' . $images[0][1]);

        [, $images] = self::convert('indexed');
        $this->assertTrue(str_contains($images[0][1], '/ColorSpace [/Indexed /DeviceRGB 3 <ff000000a0000000ffffd000>]'), $images[0][1]);

        [, $images] = self::convert('separation');
        $this->assertTrue(preg_match('/\/ColorSpace \[\/Separation \/Orange \/DeviceCMYK \d+ 0 R\]/', $images[0][1]) === 1, $images[0][1]);

        [, $images] = self::convert('bits-1-and-4');
        $this->assertTrue(str_contains($images[0][1], '/BitsPerComponent 1') && str_contains($images[1][1], '/BitsPerComponent 4'));
    }
}
