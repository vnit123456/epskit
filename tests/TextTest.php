<?php

declare(strict_types=1);

namespace Epskit\Tests;

use Epskit\EpsFile;
use Epskit\EpsToPdf;
use Epskit\PostScript\Format;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\NullDevice;

/** Text: Type 1 charstrings, Type 3 fonts and the show family of operators. */
final class TextTest extends TestCase
{
    private function stack(string $code): string
    {
        $vm = new Interpreter(new NullDevice());
        $vm->run(Fixtures::type1FontProgram() . $code);
        $this->assertNull($vm->failure, 'program failed: ' . json_encode($vm->failure));

        return implode(' ', array_map([Format::class, 'syntax'], $vm->o));
    }

    private function assertStack(string $expected, string $code): void
    {
        $this->assertSame($expected, $this->stack($code), $code);
    }

    /** The decompressed page content of the PDF made from a program that uses /TestT1. */
    private static function pdfContent(string $code): string
    {
        $eps = EpsFile::fromString("%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 100 100\n%%EndComments\n" . Fixtures::type1FontProgram() . $code . "\n%%EOF\n");

        return Fixtures::pdfStream((new EpsToPdf())->convert($eps)->pdf);
    }

    public function testStringWidthUsesCharstringWidths(): void
    {
        $this->assertStack('7.5 0.0', '/TestT1 findfont 10 scalefont setfont (AB) stringwidth');
    }

    public function testShowPaintsOutlinesAndAdvances(): void
    {
        $c = self::pdfContent('/TestT1 findfont 10 scalefont setfont 0 0 1 setrgbcolor 10 20 moveto (A) show');
        // square from (100,100) to (400,400) in glyph units → 1..4 at size 10, offset by (10, 20)
        $this->assertTrue(str_contains($c, "0 0 1 rg\n11 21 m\n14 21 l\n14 24 l\n11 24 l\nh\nf\n"), 'outline: ' . $c);
        $this->assertStack('15.0 20.0', '/TestT1 findfont 10 scalefont setfont 10 20 moveto (A) show currentpoint');
    }

    public function testSubroutinesAndShowVariants(): void
    {
        $c = self::pdfContent('/TestT1 findfont 10 scalefont setfont 0 0 moveto (B) show');
        $this->assertTrue(str_contains($c, "0.5 0 m\n1.5 0 l\n1.5 7 l\n0.5 7 l\nh\nf\n"), 'subroutine outline: ' . $c);
        $this->assertStack('20.0 0.0', '/TestT1 findfont 10 scalefont setfont 0 0 moveto (AB) [12 8] xshow currentpoint');
        $this->assertStack('9.5 1.0', '/TestT1 findfont 10 scalefont setfont 0 0 moveto 1 0.5 (AB) ashow currentpoint');
        $this->assertStack('10.5 0.0', '/TestT1 findfont 10 scalefont setfont 0 0 moveto 3 0 66 (AB) widthshow currentpoint');
        $this->assertStack('0.0 0.0 10.0 0.0', '/TestT1 findfont 10 scalefont setfont 0 0 moveto {pop pop pop} (AA) cshow currentpoint '
            . '0 0 moveto {pop pop} (AA) kshow currentpoint');
    }

    public function testCharpathAddsTheOutline(): void
    {
        $this->assertStack('1.0 1.0 4.0 4.0', '/TestT1 findfont 10 scalefont setfont newpath 0 0 moveto (A) false charpath pathbbox');
    }

    public function testScaledAndRotatedText(): void
    {
        $this->assertStack('0 5', '/TestT1 findfont [0 10 -10 0 0 0] makefont setfont 0 0 moveto (A) show currentpoint round cvi exch round cvi exch');
    }

    public function testType3Font(): void
    {
        $font = "/T3 8 dict dup begin /FontType 3 def /FontMatrix [0.01 0 0 0.01 0 0] def /FontBBox [0 0 100 100] def "
            . "/Encoding 256 array 0 1 255 {1 index exch /.notdef put} for dup 88 /box put def "
            . "/BuildGlyph {exch pop /box eq {60 0 0 0 50 50 setcachedevice 0 0 50 50 rectfill} {0 0 setcharwidth} ifelse} def end definefont pop\n";
        $eps = EpsFile::fromString("%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 100 100\n%%EndComments\n$font/T3 findfont 10 scalefont setfont 5 5 moveto (XX) show currentpoint\n%%EOF\n");
        $r = (new EpsToPdf())->convert($eps);
        $this->assertTrue($r->complete, json_encode($r->failure));
        $this->assertSame(2, $r->counts['fill']);
        $c = Fixtures::pdfStream($r->pdf);
        $this->assertTrue(str_contains($c, "5 5 m\n10 5 l\n10 10 l\n5 10 l\nh\nf\n") && str_contains($c, "11 5 m\n"), 'type 3 glyphs: ' . $c);
    }

    public function testMissingFontsAreSubstituted(): void
    {
        $vm = new Interpreter(new NullDevice());
        $vm->run('/NoSuchFont findfont 12 scalefont setfont 0 0 moveto (abc) show currentpoint');
        $this->assertNull($vm->failure);
        $this->assertSame('18.0 0.0', implode(' ', array_map([Format::class, 'syntax'], $vm->o)));
        $this->assertTrue(isset($vm->warnings['font:NoSuchFont']));
    }
}
