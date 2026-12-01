<?php

declare(strict_types=1);

namespace Epskit\Tests;

use Epskit\EpskitException;
use Epskit\Image\Raster;
use Epskit\Image\TiffReader;

final class TiffTest extends TestCase
{
    public function testGrayBothByteOrders(): void
    {
        $pixels = "\x00\x40\x80\xFF\x10\x20";
        foreach (['II', 'MM'] as $order) {
            $r = TiffReader::read(Fixtures::tiff(3, 2, 1, 8, 1, $pixels, ['order' => $order]));
            $this->assertSame([3, 2, Raster::GRAY], [$r->width, $r->height, $r->colorModel], $order);
            $this->assertSame($pixels, $r->pixels, $order);
        }
        $info = TiffReader::info(Fixtures::tiff(3, 2, 1, 8, 1, $pixels));
        $this->assertSame(3, $info['width']);
        $this->assertSame(2, $info['height']);
    }

    public function testWhiteIsZeroIsInverted(): void
    {
        $r = TiffReader::read(Fixtures::tiff(2, 1, 1, 8, 0, "\x00\xFF"));
        $this->assertSame("\xFF\x00", $r->pixels);
    }

    public function testOneBitBlackIsZero(): void
    {
        // 10 pixels per row: 1011 0000 01xx xxxx
        $r = TiffReader::read(Fixtures::tiff(10, 1, 1, 1, 1, "\xB0\x40"));
        $this->assertSame("\xFF\x00\xFF\xFF\x00\x00\x00\x00\x00\xFF", $r->pixels);
    }

    public function testRgbAndUnassociatedAlpha(): void
    {
        $rgb = "\xFF\x00\x00\x00\xFF\x00";
        $r = TiffReader::read(Fixtures::tiff(2, 1, 3, 8, 2, $rgb));
        $this->assertSame([Raster::RGB, $rgb], [$r->colorModel, $r->pixels]);

        $rgba = "\xFF\x00\x00\x80\x00\xFF\x00\xFF";
        $r = TiffReader::read(Fixtures::tiff(2, 1, 4, 8, 2, $rgba, ['extra' => [2]]));
        $this->assertSame([Raster::RGBA, $rgba], [$r->colorModel, $r->pixels]);
    }

    public function testAssociatedAlphaIsUnpremultiplied(): void
    {
        // gray 64 premultiplied by alpha 128 -> 127/128 of white
        $r = TiffReader::read(Fixtures::tiff(1, 1, 2, 8, 1, "\x40\x80", ['extra' => [1]]));
        $this->assertSame(Raster::GRAY_ALPHA, $r->colorModel);
        $this->assertSame([128, 128], $r->pixel(0, 0));
    }

    public function testUnspecifiedExtraSampleIsDropped(): void
    {
        $r = TiffReader::read(Fixtures::tiff(2, 1, 2, 8, 1, "\x10\xAA\x20\xBB", ['extra' => [0]]));
        $this->assertSame([Raster::GRAY, "\x10\x20"], [$r->colorModel, $r->pixels]);
    }

    public function testPaletteImage(): void
    {
        $map = array_fill(0, 3 * 256, 0);
        $map[1] = 0xFFFF;            // index 1: red
        $map[256 + 2] = 0x8000;      // index 2: half green
        $r = TiffReader::read(Fixtures::tiff(3, 1, 1, 8, 3, "\x01\x02\x00", ['colormap' => $map]));
        $this->assertSame("\xFF\x00\x00\x00\x80\x00\x00\x00\x00", $r->pixels);
    }

    public function testCmyk(): void
    {
        $r = TiffReader::read(Fixtures::tiff(1, 1, 4, 8, 5, "\x00\xFF\xFF\x00"));
        $this->assertSame(Raster::CMYK, $r->colorModel);
        $this->assertSame([255, 0, 0], $r->toDisplay()->pixel(0, 0));
    }

    public function testPackBitsAndLzwWithPredictorInSeveralStrips(): void
    {
        $w = 37;
        $h = 9;
        $pixels = '';
        for ($i = 0; $i < $w * $h * 3; $i++) {
            $pixels .= chr(($i * 7 + intdiv($i, 5)) & 0xFF);
        }
        $r = TiffReader::read(Fixtures::tiff($w, $h, 3, 8, 2, $pixels, ['compression' => 32773, 'rowsPerStrip' => 4]));
        $this->assertSame($pixels, $r->pixels, 'PackBits');
        $r = TiffReader::read(Fixtures::tiff($w, $h, 3, 8, 2, $pixels, ['compression' => 5, 'predictor' => 2, 'rowsPerStrip' => 2]));
        $this->assertSame($pixels, $r->pixels, 'LZW + predictor');
    }

    public function testErrors(): void
    {
        $this->assertThrows(EpskitException::class, fn () => TiffReader::read('XX*' . str_repeat("\0", 20)), 'byte-order');
        $good = Fixtures::tiff(4, 4, 1, 8, 1, str_repeat("\x80", 16));
        $this->assertThrows(EpskitException::class, fn () => TiffReader::read($good, 10), 'pixel limit');
        $truncated = Fixtures::tiff(4, 4, 1, 8, 1, str_repeat("\x80", 16));
        // Point the strip byte count past the data by cutting the pixel bytes out of the file.
        $broken = substr($truncated, 0, 8) . substr($truncated, 8 + 16);
        $this->assertThrows(EpskitException::class, fn () => TiffReader::read($broken));
    }
}
