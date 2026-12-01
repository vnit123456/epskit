<?php

declare(strict_types=1);

namespace Epskit\Tests;

use Epskit\Epsi;
use Epskit\EpsFile;
use Epskit\EpskitException;
use Epskit\Image\JpegInfo;
use Epskit\PreviewExtractor;
use Epskit\PreviewSource;
use Epskit\Xmp;

final class PreviewTest extends TestCase
{
    /** A JPEG header with only an SOF0 marker: enough for size detection, not decodable. */
    private static function fakeJpeg(int $w, int $h): string
    {
        return "\xFF\xD8\xFF\xE0\x00\x04ab\xFF\xC0\x00\x11\x08" . pack('nn', $h, $w) . "\x03\x01\x22\x00\x02\x11\x01\x03\x11\x01\xFF\xD9";
    }

    public function testAdobeMarkerIsDroppedOnlyForUntransformedCmyk(): void
    {
        $adobe = static fn (int $transform): string => "\xFF\xEE\x00\x0EAdobe\x00\x64\x00\x00\x00\x00" . chr($transform);
        $sof = static fn (int $components): string => "\xFF\xC0\x00\x11\x08\x00\x02\x00\x02" . chr($components) . str_repeat("\x01\x11\x00", 3);
        $tail = "\xFF\xDA\x00\x02\xFF\xD9";

        $cmyk = "\xFF\xD8" . $adobe(0) . $sof(4) . $tail;
        $this->assertSame(0, JpegInfo::adobeTransform($cmyk));
        $this->assertSame("\xFF\xD8" . $sof(4) . $tail, JpegInfo::withoutAdobeInversion($cmyk));

        $ycck = "\xFF\xD8" . $adobe(2) . $sof(4) . $tail;
        $this->assertSame($ycck, JpegInfo::withoutAdobeInversion($ycck), 'YCCK keeps its marker');
        $rgb = "\xFF\xD8" . $adobe(1) . $sof(3) . $tail;
        $this->assertSame($rgb, JpegInfo::withoutAdobeInversion($rgb), '3 components untouched');
        $this->assertNull(JpegInfo::adobeTransform("\xFF\xD8" . $sof(3) . $tail));
    }

    public function testXmpElementAndAttributeForms(): void
    {
        foreach ([false, true] as $attr) {
            $ps = Fixtures::ps([], '%%BeginSetup' . "\n" . Fixtures::xmp([[256, 52, self::fakeJpeg(256, 52)]], $attr));
            $t = Xmp::thumbnails($ps);
            $this->assertSame(1, count($t), $attr ? 'attribute form' : 'element form');
            $this->assertSame([256, 52, 'jpeg'], [$t[0]['width'], $t[0]['height'], $t[0]['format']]);
            $this->assertSame(self::fakeJpeg(256, 52), $t[0]['data']);
        }
    }

    public function testOnlyTheFirstXmpPacketIsUsed(): void
    {
        $ps = Fixtures::ps([], Fixtures::xmp([]) . "\n" . Fixtures::xmp([[200, 100, self::fakeJpeg(200, 100)]]));
        $this->assertSame([], Xmp::thumbnails($ps));
    }

    public function testEpsiPreview(): void
    {
        $ps = Fixtures::ps([], "%%BeginPreview: 10 2 1 2\n% 00C0\n% FF80\n%%EndPreview");
        $epsi = Epsi::fromPostScript($ps);
        $this->assertSame([10, 2, 1], [$epsi->width, $epsi->height, $epsi->depth]);
        $r = $epsi->raster();
        $this->assertSame(str_repeat("\xFF", 8) . "\x00\x00" . str_repeat("\x00", 8) . "\x00\xFF", $r->pixels);
        $bad = Epsi::fromPostScript(Fixtures::ps([], "%%BeginPreview: 10 2 1 2\n% 00\n%%EndPreview"));
        $this->assertThrows(EpskitException::class, fn () => $bad->raster(), 'truncated');
    }

    public function testIllustratorLikeFileOrdersXmpBeforeTinyTiff(): void
    {
        $ps = Fixtures::ps(['Creator' => 'x'], Fixtures::xmp([[256, 232, self::fakeJpeg(256, 232)]]));
        $tiff = Fixtures::tiff(35, 32, 1, 8, 1, str_repeat("\x80", 35 * 32));
        $set = (new PreviewExtractor())->extract(EpsFile::fromString(Fixtures::dosEps($ps, $tiff)));
        $this->assertSame(['xmp', 'dos-tiff'], array_map(static fn ($p) => $p->source->value, $set->previews));
        $this->assertSame(PreviewSource::Xmp, $set->best(200)?->source);
        $this->assertNull($set->best(300));
        $this->assertSame('image/jpeg', $set->best()->mimeType());
        $this->assertSame([], $set->warnings);
    }

    public function testPhotoshopLikeFileOrdersImageThenTiffThenThumbnail(): void
    {
        $w = 40;
        $h = 30;
        $pixels = str_repeat("\x20\x40\x60", $w * $h);
        $res = Fixtures::imageResources([1036 => Fixtures::thumbnailResource(16, 12, self::fakeJpeg(16, 12))]);
        $ps = Fixtures::photoshopEps($w, $h, 8, 3, 0, $w, 'hex', Fixtures::lineInterleave($pixels, $w, $h, 3, 0, $w), Fixtures::photoshopBlock($res));
        $tiff = Fixtures::tiff(20, 15, 1, 8, 1, str_repeat("\x40", 300));
        $set = (new PreviewExtractor())->extract(EpsFile::fromString(Fixtures::dosEps($ps, $tiff)));
        $this->assertSame(['photoshop-image', 'dos-tiff', 'photoshop-thumbnail'], array_map(static fn ($p) => $p->source->value, $set->previews));
        $best = $set->best();
        $this->assertSame(['raw', 'rgb', 40, 30], [$best->format, $best->colorModel, $best->width, $best->height]);
        $this->assertSame($pixels, $best->raster()->pixels);
        $this->assertThrows(EpskitException::class, fn () => $best->data(), 'no native file');
    }

    public function testPngOutput(): void
    {
        $this->requireGd();
        $ps = Fixtures::ps([], Fixtures::xmp([[24, 16, Fixtures::jpeg(24, 16, 255, 0, 0)]]));
        $tiff = Fixtures::tiff(4, 2, 3, 8, 2, str_repeat("\x00\x00\xFF", 8));
        $set = (new PreviewExtractor())->extract(EpsFile::fromString(Fixtures::dosEps($ps, $tiff)));

        [$w, $h, $px] = $this->pngPixel($set->bySource(PreviewSource::Xmp)->toPng(), 5, 5);
        $this->assertSame([24, 16], [$w, $h]);
        $this->assertTrue($px[0] > 240 && $px[1] < 20 && $px[2] < 20, 'XMP JPEG is red');

        [$w, $h, $px] = $this->pngPixel($set->bySource(PreviewSource::DosTiff)->toPng(), 3, 1);
        $this->assertSame([4, 2, [0, 0, 255, 0]], [$w, $h, $px]);
    }

    public function testBrokenTiffBecomesAWarning(): void
    {
        $ps = Fixtures::ps();
        $set = (new PreviewExtractor())->extract(EpsFile::fromString(Fixtures::dosEps($ps, 'not a tiff at all')));
        $this->assertSame(0, count($set));
        $this->assertSame(1, count($set->warnings));
        $this->assertTrue(str_starts_with($set->warnings[0], 'dos-tiff:'));
    }

    public function testWmfIsListedButNeverBest(): void
    {
        $set = (new PreviewExtractor())->extract(EpsFile::fromString(Fixtures::dosEps(Fixtures::ps(), null, str_repeat("\1", 40))));
        $this->assertSame(1, count($set));
        $this->assertSame('wmf', $set->previews[0]->format);
        $this->assertNull($set->best());
    }
}
