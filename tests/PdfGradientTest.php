<?php

declare(strict_types=1);

namespace Epskit\Tests;

use Epskit\EpsFile;
use Epskit\EpsToPdf;

/** Smooth shadings, functions and patterns in the PDF output. */
final class PdfGradientTest extends TestCase
{
    /** @var array<string, string>|null */
    private static ?array $samples = null;

    private static function pdf(string $name): string
    {
        self::$samples ??= Fixtures::gradientSamples();
        $r = (new EpsToPdf())->convert(EpsFile::fromString(self::$samples[$name]));
        if (!$r->complete) {
            throw new AssertionFailed($name . ': ' . json_encode($r->failure));
        }

        return $r->pdf;
    }

    /** Number of the first object whose dictionary contains $needle. */
    private static function find(string $pdf, string $needle): int
    {
        if (preg_match_all('/(?:^|\n)(\d+) 0 obj\n(.*?)\nendobj/s', $pdf, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $o) {
                if (str_contains(explode("\nstream\n", $o[2])[0], $needle)) {
                    return (int) $o[1];
                }
            }
        }
        throw new AssertionFailed('no object with ' . $needle);
    }

    public function testAxialShadingAndExponentialFunction(): void
    {
        $pdf = self::pdf('axial');
        $sh = self::find($pdf, '/ShadingType 2');
        $dict = Fixtures::pdfObject($pdf, $sh);
        $this->assertTrue(str_contains($dict, '/ColorSpace /DeviceRGB') && str_contains($dict, '/Coords [10 0 90 0]') && str_contains($dict, '/Extend [true true]'), $dict);
        preg_match('/\/Function (\d+) 0 R/', $dict, $fm);
        $this->assertSame('<< /FunctionType 2 /Domain [0 1] /C0 [1 0 0] /C1 [0 0 1] /N 1 >>', Fixtures::pdfObject($pdf, (int) $fm[1]));
        $this->assertTrue(str_contains(Fixtures::pdfStream($pdf), "/Sh$sh sh\nQ\n"), 'sh operator');
        $this->assertTrue(str_contains($pdf, "/Shading << /Sh$sh $sh 0 R >>"), 'shading resource');
    }

    public function testStitchingAndSampledFunctions(): void
    {
        $pdf = self::pdf('radial-stitched');
        $fn = Fixtures::pdfObject($pdf, self::find($pdf, '/FunctionType 3'));
        $this->assertTrue(preg_match('/\/Bounds \[0\.5\] \/Encode \[0 1 0 1\] \/Functions \[\d+ 0 R \d+ 0 R\]/', $fn) === 1, $fn);

        $pdf = self::pdf('function-sampled');
        $id = self::find($pdf, '/FunctionType 0');
        $this->assertTrue(str_contains(Fixtures::pdfObject($pdf, $id), '/Size [2 2] /BitsPerSample 8'));
        $this->assertSame('ff000000ff000000ffffff00', bin2hex(Fixtures::pdfStream($pdf, $id)));
    }

    public function testMeshShadings(): void
    {
        $pdf = self::pdf('mesh-free-array');
        $id = self::find($pdf, '/ShadingType 4');
        $this->assertTrue(str_contains(Fixtures::pdfObject($pdf, $id), '/BitsPerCoordinate 32 /BitsPerComponent 16 /BitsPerFlag 8'));
        $this->assertSame(4 * (1 + 8 + 6), strlen(Fixtures::pdfStream($pdf, $id)), 'flag + two 32-bit coordinates + three 16-bit colors per vertex');

        $pdf = self::pdf('mesh-free-string');
        $id = self::find($pdf, '/ShadingType 4');
        $this->assertSame('000a0a00005a0aff00325aff015a5a40', bin2hex(Fixtures::pdfStream($pdf, $id)), 'string data copied');
    }

    public function testShadingPattern(): void
    {
        $pdf = self::pdf('pattern-shading');
        $p = self::find($pdf, '/PatternType 2');
        $this->assertTrue(str_contains(Fixtures::pdfObject($pdf, $p), '/Matrix [1 0 0 1 0 0]'));
        $this->assertTrue(str_contains(Fixtures::pdfStream($pdf), "/Pattern cs /P$p scn\n"), 'fill with the pattern');
    }

    public function testTilingPatterns(): void
    {
        $pdf = self::pdf('tiling-colored');
        $p = self::find($pdf, '/PatternType 1');
        $dict = Fixtures::pdfObject($pdf, $p);
        $this->assertTrue(str_contains($dict, '/PaintType 1 /TilingType 1 /BBox [0 0 20 20] /XStep 20 /YStep 20 /Matrix [1 0 0 1 5 5]'), $dict);
        $this->assertTrue(str_contains(Fixtures::pdfStream($pdf, $p), "1 0 0 rg\n0 0 m\n10 0 l\n"), 'cell drawn in pattern space');
        preg_match('/\/Resources (\d+) 0 R/', $dict, $rm);
        $this->assertTrue(!str_contains(Fixtures::pdfObject($pdf, (int) $rm[1]), "/P$p "), 'a pattern does not list itself in its resources');

        $pdf = self::pdf('tiling-uncolored');
        $p = self::find($pdf, '/PaintType 2');
        $c = Fixtures::pdfStream($pdf);
        $this->assertTrue(preg_match('/\/(CS\d+) cs 0 0\.6 0 \/P' . $p . ' scn\n/', $c, $cm) === 1, 'uncolored pattern with a color: ' . $c);
        $this->assertTrue(str_contains($pdf, '/' . $cm[1] . ' [/Pattern /DeviceRGB]'), 'pattern color space over DeviceRGB');
        $this->assertTrue(!str_contains(Fixtures::pdfStream($pdf, $p), ' rg'), 'uncolored cell has no color operators');
    }
}
