<?php

declare(strict_types=1);

namespace Epskit\Tests;

use Epskit\Image\ColorConvert;
use Epskit\Image\PngWriter;
use Epskit\Image\Raster;

final class PngTest extends TestCase
{
    public function testHeaderAndChunks(): void
    {
        $png = PngWriter::write(new Raster(3, 2, Raster::RGB, str_repeat("\x10\x20\x30", 6)), 6, 160);
        $this->assertSame("\x89PNG\r\n\x1A\n", substr($png, 0, 8));
        $ihdr = unpack('Nlen/a4type/Nw/Nh/Cdepth/Ccolor', $png, 8);
        $this->assertSame([13, 'IHDR', 3, 2, 8, 2], array_values($ihdr));
        $this->assertTrue(str_contains($png, 'pHYs'), 'pHYs chunk written');
        $this->assertSame('IEND', substr($png, -8, 4));
    }

    public function testPixelsReadBackWithGd(): void
    {
        $this->requireGd();
        $png = PngWriter::write(new Raster(2, 2, Raster::RGB, "\xFF\x00\x00\x00\xFF\x00\x00\x00\xFF\xFF\xFF\xFF"));
        [$w, $h, $px] = $this->pngPixel($png, 1, 1);
        $this->assertSame([2, 2], [$w, $h]);
        $this->assertSame([255, 255, 255, 0], $px);
        $this->assertSame([0, 0, 255, 0], $this->pngPixel($png, 0, 1)[2]);

        $gray = PngWriter::write(new Raster(2, 1, Raster::GRAY, "\x00\x80"));
        $this->assertSame([128, 128, 128, 0], $this->pngPixel($gray, 1, 0)[2]);

        $alpha = PngWriter::write(new Raster(1, 1, Raster::RGBA, "\x00\x00\xFF\x00"));
        $this->assertSame(127, $this->pngPixel($alpha, 0, 0)[2][3], 'fully transparent (GD alpha 127)');
    }

    public function testCmykAndLabConversions(): void
    {
        $this->assertSame("\xFF\xFF\xFF\x00\x00\x00\x00\xFF\xFF", ColorConvert::cmykToRgb("\x00\x00\x00\x00\x00\x00\x00\xFF\xFF\x00\x00\x00"));
        // Lab white (L=100), black (L=0), and a saturated red-ish color.
        $rgb = ColorConvert::labToRgb("\xFF\x80\x80\x00\x80\x80");
        $this->assertSame([255, 255, 255, 0, 0, 0], array_values(unpack('C*', $rgb)));
        $red = array_values(unpack('C*', ColorConvert::labToRgb(chr(136) . chr(128 + 80) . chr(128 + 67))));
        $this->assertTrue($red[0] > 200 && $red[1] < 60 && $red[2] < 60, 'Lab 53/80/67 is red, got ' . implode(',', $red));
    }
}
