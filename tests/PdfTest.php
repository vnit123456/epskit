<?php

declare(strict_types=1);

namespace Epskit\Tests;

use Epskit\EpsFile;
use Epskit\EpsToPdf;
use Epskit\Pdf\PdfWriter;
use Epskit\PdfResult;

/** EPS → PDF: file structure, paths, strokes, clipping and colors. */
final class PdfTest extends TestCase
{
    private static function eps(string $body, string $bbox = '0 0 100 50'): EpsFile
    {
        return EpsFile::fromString("%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: $bbox\n%%EndComments\n$body\n%%EOF\n%AI9_PrivateDataBegin garbage {{{\n");
    }

    private static function convert(string $body, string $bbox = '0 0 100 50'): PdfResult
    {
        return (new EpsToPdf())->convert(self::eps($body, $bbox));
    }

    /** The decompressed page content stream. */
    private static function content(string $pdf): string
    {
        return Fixtures::pdfStream($pdf);
    }

    public function testFileStructureAndCrossReference(): void
    {
        $r = self::convert('0 0 1 setrgbcolor 10 10 moveto 90 10 lineto 90 40 lineto closepath fill');
        $pdf = $r->pdf;
        $this->assertTrue(str_starts_with($pdf, "%PDF-1.7\n"), 'header');
        $this->assertTrue(str_ends_with($pdf, "%%EOF\n"), 'trailer');
        preg_match('/startxref\n(\d+)\n/', $pdf, $m);
        $xref = (int) $m[1];
        $this->assertSame('xref', substr($pdf, $xref, 4));
        preg_match_all('/^(\d{10}) 00000 n $/m', substr($pdf, $xref), $entries);
        foreach ($entries[1] as $i => $offset) {
            $this->assertSame(($i + 1) . ' 0 obj', substr($pdf, (int) $offset, strlen(($i + 1) . ' 0 obj')), 'xref entry ' . ($i + 1));
        }
        $this->assertTrue(str_contains($pdf, '/MediaBox [0 0 100 50]'), 'MediaBox from the bounding box');
        $this->assertTrue($r->complete);
        $this->assertSame(1, $r->counts['fill']);
    }

    public function testFillAndColors(): void
    {
        $c = self::content(self::convert('0 0 1 setrgbcolor 10 10 moveto 90 10 lineto 90 40 lineto closepath fill '
            . '0.5 setgray 0 0 10 10 rectfill 0.1 0.2 0.3 0.4 setcmykcolor 5 5 moveto 6 6 lineto 5 6 lineto eofill')->pdf);
        $this->assertTrue(str_contains($c, "0 0 1 rg\n10 10 m\n90 10 l\n90 40 l\nh\nf\n"), 'RGB fill: ' . $c);
        $this->assertTrue(str_contains($c, "0.5 g\n0 0 m\n10 0 l\n10 10 l\n0 10 l\nh\nf\n"), 'rectfill');
        $this->assertTrue(str_contains($c, "0.1 0.2 0.3 0.4 k\n") && str_contains($c, "f*\n"), 'CMYK even-odd fill');
    }

    public function testStrokeIsWrittenInUserSpace(): void
    {
        $c = self::content(self::convert('2 2 scale 3 setlinewidth 1 setlinecap [2 1] 0 setdash 0 0 moveto 10 10 lineto stroke')->pdf);
        $this->assertTrue(str_contains($c, "q\n2 0 0 2 0 0 cm\n3 w 1 J 0 j 10 M\n[2 1] 0 d\n0 G\n0 0 m\n10 10 l\nS\nQ\n"), 'stroke: ' . $c);
    }

    public function testClipGroupsAreShared(): void
    {
        $c = self::content(self::convert('0 0 50 50 rectclip 0 0 10 10 rectfill 20 20 10 10 rectfill initclip 0 0 5 5 rectfill')->pdf);
        $this->assertSame(1, substr_count($c, 'W n'), 'one clip for both fills');
        $this->assertSame(1, substr_count($c, "q\n"), 'one clip group');
        $this->assertSame(1, substr_count($c, "Q\n"), 'group closed before the unclipped fill');
        $this->assertSame(3, substr_count($c, "f\n"));
    }

    public function testSpotColorsKeepTheirColorSpace(): void
    {
        $pdf = self::convert('[/Separation /Spot /DeviceCMYK {dup 0.5 mul 0 0}] setcolorspace 0.5 setcolor 0 0 10 10 rectfill')->pdf;
        $this->assertTrue(str_contains(self::content($pdf), "/CS1 cs 0.5 scn
"), 'fill in the spot color space');
        $this->assertTrue(preg_match('/\/ColorSpace << \/CS1 \[\/Separation \/Spot \/DeviceCMYK (\d+) 0 R\] >>/', $pdf, $m) === 1, 'Separation resource');
        $fn = Fixtures::pdfObject($pdf, (int) $m[1]);
        $this->assertTrue(str_contains($fn, '/FunctionType 0 /Domain [0 1] /Range [0 1 0 1 0 1 0 1] /Size [256]'), 'sampled tint transform: ' . $fn);
        $samples = Fixtures::pdfStream($pdf, (int) $m[1]);
        $this->assertSame([255, 128, 0, 0], array_values(unpack('C4', $samples, 255 * 4)), 'tint 1 → C=1, M=0.5');
    }

    public function testErrorsStillProduceAPdf(): void
    {
        $r = self::convert('0 0 10 10 rectfill nosuchoperator 20 20 10 10 rectfill');
        $this->assertTrue(!$r->complete, 'incomplete');
        $this->assertSame('undefined', $r->failure['error'] ?? null);
        $this->assertSame(1, $r->counts['fill']);
        $this->assertTrue(str_starts_with($r->pdf, '%PDF-'));
    }

    public function testEmptyBoundingBoxFallsBackToLetter(): void
    {
        $this->assertTrue(str_contains(self::convert('', '0 0 0 0')->pdf, '/MediaBox [0 0 612 792]'));
    }

    public function testNumbersAndNames(): void
    {
        $this->assertSame(['0', '1.5', '-0.3333', '2', '0'], [PdfWriter::num(0.0), PdfWriter::num(1.5), PdfWriter::num(-1 / 3), PdfWriter::num(2.00001), PdfWriter::num(-0.00001)]);
        $this->assertSame('/A#20B#2F#C3', PdfWriter::name("A B/\xC3"));
        $this->assertSame('(a\\(b\\)\\\\)', PdfWriter::str('a(b)\\'));
    }
}
