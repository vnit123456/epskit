<?php

declare(strict_types=1);

namespace Epskit\Tests;

use Epskit\EpskitException;
use Epskit\Image\Raster;
use Epskit\Photoshop\ImageData;
use Epskit\Photoshop\ImageResources;

final class PhotoshopTest extends TestCase
{
    private static function rgbPixels(int $w, int $h): string
    {
        $s = '';
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $s .= chr($x * 40) . chr($y * 60) . chr(($x + $y) * 20);
            }
        }

        return $s;
    }

    public function testRgbWithPadChannelInEveryTransport(): void
    {
        [$w, $h] = [5, 3];
        $pixels = self::rgbPixels($w, $h);
        $raw = Fixtures::lineInterleave($pixels, $w, $h, 3, 1, 8);
        foreach (['hex', 'binary', 'a85'] as $transport) {
            foreach (["\r\n", "\r", "\n"] as $eol) {
                $ps = Fixtures::photoshopEps($w, $h, 8, 3, 1, 8, $transport, $raw, '', $eol);
                $image = ImageData::fromPostScript($ps);
                $label = $transport . ' ' . bin2hex($eol);
                $this->assertTrue($image !== null && !$image->isJpeg(), $label);
                $r = $image->raster();
                $this->assertSame([5, 3, Raster::RGB], [$r->width, $r->height, $r->colorModel], $label);
                $this->assertSame($pixels, $r->pixels, $label);
            }
        }
    }

    public function testGrayCmykAndLab(): void
    {
        $gray = "\x00\x55\xAA\xFF";
        $ps = Fixtures::photoshopEps(2, 2, 8, 1, 0, 2, 'hex', Fixtures::lineInterleave($gray, 2, 2, 1, 0, 2));
        $this->assertSame([Raster::GRAY, $gray], [ImageData::fromPostScript($ps)->raster()->colorModel, ImageData::fromPostScript($ps)->raster()->pixels]);

        $cmyk = "\x00\x00\x00\x00\xFF\x00\x00\x00";
        $ps = Fixtures::photoshopEps(2, 1, 8, 4, 1, 2, 'binary', Fixtures::lineInterleave($cmyk, 2, 1, 4, 1, 2));
        $r = ImageData::fromPostScript($ps)->raster();
        $this->assertSame([Raster::CMYK, $cmyk], [$r->colorModel, $r->pixels]);
        $this->assertSame([0, 255, 255], $r->toDisplay()->pixel(1, 0), 'full cyan');

        $lab = "\xFF\x80\x80";
        $ps = Fixtures::photoshopEps(1, 1, 8, 2, 0, 1, 'hex', Fixtures::lineInterleave($lab, 1, 1, 3, 0, 1));
        $r = ImageData::fromPostScript($ps)->raster();
        $this->assertSame(Raster::LAB, $r->colorModel);
        $this->assertSame([255, 255, 255], $r->toDisplay()->pixel(0, 0));
    }

    public function testOneBitBitmapWhereOneIsWhite(): void
    {
        // 10 pixels wide, 2 bytes per row; block of 2.
        $ps = Fixtures::photoshopEps(10, 1, 1, 1, 0, 2, 'hex', "\xF0\xC0");
        $r = ImageData::fromPostScript($ps)->raster();
        $this->assertSame("\xFF\xFF\xFF\xFF\x00\x00\x00\x00\xFF\xFF", $r->pixels);
    }

    public function testDuotonePaletteIsApplied(): void
    {
        $table = '';
        for ($i = 0; $i < 256; $i++) {
            $table .= chr($i) . chr(intdiv($i, 2)) . chr(0);
        }
        $header = "/PhotoshopDuotoneAltColorSpace [ /Indexed [ /CIEBasedABC << /WhitePoint [0.9505 1 1.089] >> ] 255\r\n<"
            . implode("\r\n", str_split(strtoupper(bin2hex($table)), 64)) . "\r\n> ] def";
        $ps = Fixtures::photoshopEps(2, 1, 8, 1, 0, 2, 'hex', "\x00\xC8", $header);
        $image = ImageData::fromPostScript($ps);
        $this->assertSame(768, strlen((string) $image->duotonePalette()));
        $r = $image->raster(1000, $image->duotonePalette());
        $this->assertSame([Raster::RGB, "\x00\x00\x00\xC8\x64\x00"], [$r->colorModel, $r->pixels]);
    }

    public function testJpegData(): void
    {
        $this->requireGd();
        $jpeg = Fixtures::jpeg(6, 4, 0, 128, 255);
        foreach (['jpeg-a85', 'jpeg-binary'] as $transport) {
            $image = ImageData::fromPostScript(Fixtures::photoshopEps(6, 4, 8, 3, 0, 1, $transport, $jpeg));
            $this->assertTrue($image->isJpeg(), $transport);
            $this->assertSame(bin2hex($jpeg), bin2hex(rtrim($image->jpeg(), "\r\n")), $transport);
            $this->assertThrows(EpskitException::class, fn () => $image->raster(), 'use jpeg()');
        }
    }

    public function testDamagedData(): void
    {
        $ps = Fixtures::photoshopEps(4, 4, 8, 1, 0, 4, 'hex', str_repeat("\x11", 8)); // half the data
        $this->assertThrows(EpskitException::class, fn () => ImageData::fromPostScript($ps)->raster(), 'ends early');
        $ps = str_replace("\r\nbeginimage\r\n", "\r\nstartdata\r\n", Fixtures::photoshopEps(1, 1, 8, 1, 0, 1, 'hex', "\x00"));
        $this->assertThrows(EpskitException::class, fn () => ImageData::fromPostScript($ps)->raster(), 'not found');
        $big = Fixtures::photoshopEps(100, 100, 8, 1, 0, 100, 'binary', str_repeat("\0", 10000));
        $this->assertThrows(EpskitException::class, fn () => ImageData::fromPostScript($big)->raster(500), 'pixel limit');
        $this->assertNull(ImageData::fromPostScript(Fixtures::ps()));
    }

    public function testThumbnailResource(): void
    {
        $jpeg = "\xFF\xD8fake";
        $res = Fixtures::imageResources([1005 => 'abc', 1036 => Fixtures::thumbnailResource(160, 120, $jpeg), 1033 => 'old']);
        $ps = Fixtures::ps([], Fixtures::photoshopBlock($res, "\r"), "\r");
        $r = ImageResources::fromPostScript($ps);
        $this->assertSame([1005, 1036, 1033], $r->ids());
        $this->assertSame('abc', $r->get(1005));
        $t = $r->thumbnail();
        $this->assertSame([160, 120, $jpeg, false], [$t['width'], $t['height'], $t['jpeg'], $t['bgr']]);
        $this->assertNull(ImageResources::fromPostScript(Fixtures::ps()));
    }
}
