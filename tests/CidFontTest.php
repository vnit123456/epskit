<?php

declare(strict_types=1);

namespace Epskit\Tests;

use Epskit\EpsFile;
use Epskit\EpsToPdf;
use Epskit\PostScript\FontResources;
use Epskit\PostScript\Fonts\OpenTypeFont;
use Epskit\PostScript\Format;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\NullDevice;

/** CID-keyed fonts: CMaps, CIDFontType 0 (GlyphDirectory and GlyphData), Type 0 fonts, substitute fonts. */
final class CidFontTest extends TestCase
{
    private function stack(string $code, bool $binary = false): string
    {
        $vm = new Interpreter(new NullDevice());
        $vm->run(Fixtures::cidFontProgram($binary) . $code);
        $this->assertNull($vm->failure, 'program failed: ' . json_encode($vm->failure));

        return implode(' ', array_map([Format::class, 'syntax'], $vm->o));
    }

    private function assertStack(string $expected, string $code, bool $binary = false): void
    {
        $this->assertSame($expected, $this->stack($code, $binary), $code);
    }

    private static function pdf(string $code, ?FontResources $resources = null, string $prolog = ''): \Epskit\PdfResult
    {
        $eps = EpsFile::fromString("%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 100 100\n%%EndComments\n"
            . ($prolog === '' ? Fixtures::cidFontProgram() : $prolog) . $code . "\n%%EOF\n");

        return (new EpsToPdf(fontResources: $resources ?? new FontResources()))->convert($eps);
    }

    public function testStartDataDefinesTheCidFont(): void
    {
        $this->assertStack('3 true 74', 'countdictstack /TestCIDData /CIDFont resourcestatus {pop pop true} {false} ifelse '
            . '/TestCIDData /CIDFont findresource /GlyphData get length');
        $this->assertStack('3 74', 'countdictstack /TestCIDData /CIDFont findresource /GlyphData get length', true);
    }

    public function testCMapCodesAndWidths(): void
    {
        $show = '/TestType0 findfont 10 scalefont setfont ';
        $this->assertStack('7.5 0.0', $show . '(AB) stringwidth', );
        $this->assertStack('5.0 0.0', $show . '(\201\100) stringwidth');       // 8140 → CID 100
        $this->assertStack('10.0 0.0', $show . '(\201\101) stringwidth');      // CID 101 has no glyph: CID 0
        $this->assertStack('3.0 0.0', $show . '(\001) stringwidth');           // notdefrange → CID 3
        $this->assertStack('10.0 0.0', $show . '(\240) stringwidth');          // outside the codespace: CID 0
        $this->assertStack('65 33088 66', $show . '{pop pop} (A\201\100B) cshow');
        $this->assertStack('7.5 0.0', '/TD /Test-H [/TestCIDData] composefont 10 scalefont setfont (AB) stringwidth');
    }

    public function testShowPaintsCidGlyphs(): void
    {
        $r = self::pdf('/TestType0 findfont 10 scalefont setfont 0 0 1 setrgbcolor 10 20 moveto (AB) show');
        $this->assertTrue($r->complete && $r->warnings === [], json_encode([$r->failure, $r->warnings]));
        $c = Fixtures::pdfStream($r->pdf);
        $this->assertTrue(str_contains($c, "11 21 m\n14 21 l\n14 24 l\n11 24 l\nh\n"), 'square at the current point: ' . $c);
        $this->assertTrue(str_contains($c, "15.5 20 m\n16.5 20 l\n16.5 27 l\n15.5 27 l\nh\n"), 'subroutine glyph after the advance: ' . $c);

        $c = Fixtures::pdfStream(self::pdf('/TD /Test-H [/TestCIDData] composefont 10 scalefont setfont 0 0 moveto (B) show')->pdf);
        $this->assertTrue(str_contains($c, "0.5 0 m\n1.5 0 l\n1.5 7 l\n0.5 7 l\nh\n"), 'subroutine from the SubrMap: ' . $c);
    }

    public function testVerticalWritingMode(): void
    {
        $this->assertStack('0.0 -20.0', '/TestType0V findfont 10 scalefont setfont (AB) stringwidth');
        $c = Fixtures::pdfStream(self::pdf('/TestType0V findfont 10 scalefont setfont 10 20 moveto (A) show')->pdf);
        // the glyph origin moves by v = (w0x / 2, 880) = (250, 880) units: the square starts at (8.5, 12.2)
        $this->assertTrue(str_contains($c, "8.5 12.2 m\n"), 'vertical origin: ' . $c);
    }

    public function testOpenTypeCffOutlines(): void
    {
        $f = new OpenTypeFont(Fixtures::otf());
        $this->assertSame(1000, $f->unitsPerEm);
        $this->assertSame(1, $f->glyphForUnicode(0x41));
        $this->assertSame(0, $f->glyphForUnicode(0x42));
        $this->assertSame(600, $f->advance(1));
        $this->assertSame([['m', 100.0, 100.0], ['l', 400.0, 100.0], ['l', 400.0, 400.0], ['l', 100.0, 400.0], ['h']], $f->outline(1));
    }

    public function testSubstituteFontForMissingCidFont(): void
    {
        $dir = sys_get_temp_dir() . '/epskit-test-' . bin2hex(random_bytes(4));
        mkdir($dir . '/Adobe-Japan1-7/CMap', 0777, true);
        mkdir($dir . '/fonts');
        try {
            file_put_contents($dir . '/fonts/test.otf', Fixtures::otf());
            file_put_contents($dir . '/Adobe-Japan1-7/cid2code.txt', "# test\nCID\tUniJIS-UTF32\tUniJIS-UCS2-HW\n34\t00000041\t*\n260\t*\t0041\n");
            file_put_contents($dir . '/Adobe-Japan1-7/CMap/TestSub-H', "%!PS-Adobe-3.0 Resource-CMap\n"
                . "/CIDInit /ProcSet findresource begin 12 dict begin begincmap\n"
                . "/CIDSystemInfo 3 dict dup begin /Registry (Adobe) def /Ordering (Japan1) def /Supplement 7 def end def\n"
                . "/CMapName /TestSub-H def /CMapType 1 def /WMode 0 def\n"
                . "1 begincodespacerange <00> <FF> endcodespacerange\n2 begincidchar <41> 34 <42> 260 endcidchar\n"
                . "endcmap CMapName currentdict /CMap defineresource pop end end\n");
            $res = FontResources::fromFolder($dir, ['Adobe-Japan1' => 'fonts/test.otf']);
            $this->assertNull($res->cmapSource('../fonts/test.otf'), 'names cannot leave the CMap folders');

            $r = self::pdf('/Missing-Font-TestSub-H findfont 10 scalefont setfont 0 0 moveto (A) show currentpoint '
                . '(B) stringwidth /TestSub-H /CMap resourcestatus', $res, ' ');
            $this->assertTrue($r->complete, json_encode($r->failure));
            $this->assertSame(['font substituted: Missing-Font (drawn with test.otf)'], $r->warnings);
            $c = Fixtures::pdfStream($r->pdf);
            $this->assertTrue(str_contains($c, "1 1 m\n4 1 l\n4 4 l\n1 4 l\nh\n"), 'substitute glyph: ' . $c);

            $vm = new Interpreter(new NullDevice(), fontResources: $res);
            $vm->run('/Missing-Font-TestSub-H findfont 10 scalefont setfont 0 0 moveto (A) show currentpoint (B) stringwidth');
            // A: advance 600 units; B (CID 260, half-width): 500 units
            $this->assertSame('6.0 0.0 5.0 0.0', implode(' ', array_map([Format::class, 'syntax'], $vm->o)));

            // Illustrator (?set) looks a font up first and takes it as installed only when its FontName is the
            // name asked for; otherwise it defines the copy embedded in the file, which replaces the substitute
            $vm = new Interpreter(new NullDevice(), fontResources: $res);
            $vm->run('/Missing-Font-TestSub-H findfont /FontName get /Missing-Font-TestSub-H eq '
                . '/Missing-Font-TestSub-H 4 dict dup /CIDFontType 0 put dup /CIDFontName /Missing-Font-TestSub-H put /CIDFont defineresource pop');
            $this->assertNull($vm->failure);
            $this->assertSame('false', implode(' ', array_map([Format::class, 'syntax'], $vm->o)), 'a substitute does not carry the name');
            $this->assertSame([], $vm->warnings, 'the embedded font is used: no substitution warning');

            $vm = new Interpreter(new NullDevice());
            $vm->run('/Missing-Font-TestSub-H findfont pop');
            $this->assertSame(['font substituted: Missing-Font-TestSub-H'], array_values($vm->warnings), 'without resources: placeholder');
        } finally {
            foreach (['/fonts/test.otf', '/Adobe-Japan1-7/cid2code.txt', '/Adobe-Japan1-7/CMap/TestSub-H'] as $f) {
                @unlink($dir . $f);
            }
            foreach (['/fonts', '/Adobe-Japan1-7/CMap', '/Adobe-Japan1-7', ''] as $d) {
                @rmdir($dir . $d);
            }
        }
    }
}
