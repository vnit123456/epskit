<?php

declare(strict_types=1);

namespace Epskit\Tests;

use Epskit\EpsFile;
use Epskit\EpsToPdf;
use Epskit\EpskitException;
use Epskit\Pdf\IccProfile;
use Epskit\Render\Pdfium;
use Epskit\Thumbnailer;

final class IccProfileTest extends TestCase
{
    /** An EPS carrying $profile the way Photoshop writes it: hex lines in comments, old Mac line ends. */
    private static function eps(string $profile, string $body, string $eol = "\r"): string
    {
        $hex = implode($eol, array_map(static fn (string $l): string => '% ' . $l, str_split(strtoupper(bin2hex($profile)), 64)));

        return "%!PS-Adobe-3.0 EPSF-3.0{$eol}%%BoundingBox: 0 0 20 10{$eol}%%EndComments{$eol}"
            . "%%BeginICCProfile: (Photoshop Profile) -1 Hex{$eol}$hex{$eol}%%EndICCProfile{$eol}$body{$eol}%%EOF{$eol}";
    }

    public function testHeaderChecks(): void
    {
        $gray = Fixtures::iccProfile();
        $p = IccProfile::fromBytes($gray);
        $this->assertTrue($p !== null && $p->family === 'DeviceGray' && $p->components === 1 && $p->data === $gray);
        $cmyk = IccProfile::fromBytes(Fixtures::iccProfile(space: 'CMYK') . 'trailing bytes');
        $this->assertTrue($cmyk !== null && $cmyk->family === 'DeviceCMYK' && $cmyk->components === 4, 'CMYK');
        $this->assertSame(strlen(Fixtures::iccProfile(space: 'CMYK')), strlen($cmyk->data), 'cut to the declared size');
        $this->assertSame('DeviceRGB', IccProfile::fromBytes(Fixtures::iccProfile(space: 'RGB '))?->family);

        $this->assertNull(IccProfile::fromBytes(Fixtures::iccProfile(space: 'Lab ')), 'other spaces are not device spaces');
        $this->assertNull(IccProfile::fromBytes(substr($gray, 0, 100)), 'too short');
        $this->assertNull(IccProfile::fromBytes(substr_replace($gray, 'xxxx', 36, 4)), 'no acsp signature');
        $this->assertNull(IccProfile::fromBytes(substr_replace($gray, pack('N', 1 << 30), 0, 4)), 'declared size beyond the data');
    }

    public function testFoundInPostScript(): void
    {
        $gray = Fixtures::iccProfile(2.2);
        $this->assertSame($gray, EpsFile::fromString(self::eps($gray, '0 setgray'))->iccProfile()?->data, 'CR lines');
        $this->assertSame($gray, EpsFile::fromString(self::eps($gray, '0 setgray', "\r\n"))->iccProfile()?->data, 'CRLF lines');
        $this->assertNull(EpsFile::fromString("%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 1 1\n0 setgray\n")->iccProfile());

        $binary = str_replace('-1 Hex', '-1 Binary', self::eps($gray, ''));
        $this->assertNull(EpsFile::fromString($binary)->iccProfile(), 'only hex profiles');
        $unterminated = str_replace('%%EndICCProfile', '', self::eps($gray, ''));
        $this->assertNull(EpsFile::fromString($unterminated)->iccProfile(), 'no end');
        // the profile of an image placed in another document belongs to that image only
        $placed = "%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 20 10\n%%BeginDocument: photo.eps\n" . self::eps($gray, '', "\n") . "%%EndDocument\n";
        $this->assertNull(EpsFile::fromString($placed)->iccProfile(), 'inside %%BeginDocument');
    }

    public function testColorsAndImagesUseTheProfile(): void
    {
        $profile = Fixtures::iccProfile(space: 'CMYK');
        $eps = self::eps($profile, '0 0 1 0 setcmykcolor 0 0 10 10 rectfill 0.5 setgray 10 0 5 10 rectfill '
            . '1 1 8 [1 0 0 1 0 0] {<00FF8040>} false 4 colorimage');
        $result = (new EpsToPdf())->convert(EpsFile::fromString($eps));
        $this->assertTrue($result->complete, json_encode($result->failure));
        $pdf = $result->pdf;
        $this->assertSame(1, preg_match_all('#(\d+) 0 obj\n<<[^\n]* /N 4 /Alternate /DeviceCMYK#', $pdf, $all), 'the profile is written once');
        $m = [1 => $all[1][0]];
        $this->assertSame($profile, Fixtures::pdfStream($pdf, (int) $m[1]), 'unchanged');
        $content = Fixtures::pdfStream($pdf);
        $this->assertTrue(str_contains($content, ' cs 0 0 1 0 scn'), 'CMYK color in the ICC space: ' . $content);
        $this->assertTrue(!str_contains($content, ' k') && str_contains($content, '0.5 g'), 'grey is not CMYK: unchanged');
        $this->assertTrue(str_contains($pdf, "/ColorSpace [/ICCBased {$m[1]} 0 R]"), 'image in the ICC space');

        $plain = (new EpsToPdf())->convert(EpsFile::fromString("%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 10 10\n0 0 1 0 setcmykcolor 0 0 10 10 rectfill\n"))->pdf;
        $this->assertTrue(!str_contains($plain, 'ICCBased') && str_contains(Fixtures::pdfStream($plain), '0 0 1 0 k'), 'no profile: device CMYK');
    }

    public function testGreyProfileReplacesTheDisplayCurve(): void
    {
        $this->requireGd();
        try {
            $renderer = Pdfium::renderer();
        } catch (EpskitException) {
            $this->skip('needs PDFium');
        }
        $thumb = new Thumbnailer($renderer);
        $body = '0.5 setgray 0 0 20 10 rectfill';
        $plain = "%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 20 10\n%%EndComments\n$body\n%%EOF\n";
        // without a profile, grey goes through the display curve sRGB(g^1.8): 0.5 → 146
        [, , $rgb] = $this->pngPixel($thumb->fromString($plain, 72)->image, 10, 5);
        $this->assertTrue(abs($rgb[0] - 146) <= 2, 'display curve: ' . $rgb[0]);
        // a linear grey profile (gamma 1.0): 0.5 is half the light, sRGB 188
        [, , $rgb] = $this->pngPixel($thumb->fromString(self::eps(Fixtures::iccProfile(1.0), $body), 72)->image, 10, 5);
        $this->assertTrue(abs($rgb[0] - 188) <= 3, 'profile gamma 1.0: ' . $rgb[0]);
        // gamma 2.2: close to sRGB itself, 0.5 → about 128
        [, , $rgb] = $this->pngPixel($thumb->fromString(self::eps(Fixtures::iccProfile(2.2), $body), 72)->image, 10, 5);
        $this->assertTrue(abs($rgb[0] - 128) <= 6, 'profile gamma 2.2: ' . $rgb[0]);
    }
}
