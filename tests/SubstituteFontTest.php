<?php

declare(strict_types=1);

namespace Epskit\Tests;

use Epskit\EpsFile;
use Epskit\EpsToPdf;
use Epskit\PostScript\FontResources;
use Epskit\PostScript\Fonts\CidSubstitute;
use Epskit\PostScript\Fonts\GlyphNames;
use Epskit\PostScript\Fonts\OpenTypeFont;
use Epskit\PostScript\Format;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\NullDevice;

/** TrueType outlines, glyph names, base-font substitutes and the bundled resources. */
final class SubstituteFontTest extends TestCase
{
    private static function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/epskit-test-' . bin2hex(random_bytes(4));
        mkdir($dir);

        return $dir;
    }

    private static function removeDir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }

    public function testTrueTypeOutlines(): void
    {
        foreach ([false, true] as $collection) {
            $f = new OpenTypeFont(Fixtures::ttf($collection));
            $this->assertSame(2048, $f->unitsPerEm);
            $this->assertSame([1, 2, 0], [$f->glyphForUnicode(0x41), $f->glyphForUnicode(0x42), $f->glyphForUnicode(0x43)]);
            $this->assertSame([1100, 700], [$f->advance(1), $f->advance(2)]);
            $q = 2048 / 3;
            $this->assertSame([['m', 0.0, 0.0], ['l', 1024.0, 0.0], ['c', 1024.0, $q, $q, 1024.0, 0.0, 1024.0], ['l', 0.0, 0.0], ['h']],
                $f->outline(1), 'quadratic segment as a cubic one');
            $composite = $f->outline(2);
            $this->assertSame(['m', 100.0, 0.0], $composite[0]);
            $this->assertSame(['l', 612.0, 0.0], $composite[1], 'component scaled by 0.5 and moved by 100');
        }
        $this->assertThrows(\RuntimeException::class, static fn () => new OpenTypeFont("not a font at all"));
    }

    public function testGlyphNames(): void
    {
        $this->assertSame([65, 0xE9, 0x2019, 0x2D, 0x2212, 0x20AC, 0x3042, 97, 0x1F600, null],
            array_map([GlyphNames::class, 'unicode'], ['A', 'eacute', 'quoteright', 'hyphen', 'minus', 'Euro', 'uni3042', 'a.sc', 'u1F600', 'nosuchglyph']));
    }

    public function testBaseFontChoice(): void
    {
        $r = new FontResources(families: ['sans' => ['s0', 's1', 's2', 's3'], 'serif' => ['r0', 'r1', 'r2', 'r3'], 'mono' => ['m0', 'm1']],
            fonts: ['Special-Font' => 'special']);
        $this->assertSame(['s3', 'r2', 'm1', 'm1', 's0', 'special', null],
            array_map([$r, 'baseFontFile'], ['Helvetica-BoldOblique', 'Times-Italic', 'Courier-Bold', 'Courier-BoldOblique', 'MyriadPro-Regular', 'Special-Font', 'Symbol']));
        $this->assertNull((new FontResources())->baseFontFile('Helvetica'), 'no families: no substitute');
    }

    public function testMissingBaseFontIsDrawnWithTheSubstitute(): void
    {
        $dir = self::tempDir();
        try {
            file_put_contents($dir . '/sans.ttf', Fixtures::ttf());
            $res = new FontResources(families: ['sans' => [$dir . '/sans.ttf']]);
            $vm = new Interpreter(new NullDevice(), fontResources: $res);
            // the copy made to re-encode the font keeps its glyphs
            $vm->run('/Helvetica findfont dup length dict begin {1 index /FID ne {def} {pop pop} ifelse} forall '
                . '/Encoding ISOLatin1Encoding def currentdict end /H2 exch definefont pop '
                . '/H2 findfont 20.48 scalefont setfont (AB) stringwidth (C) stringwidth');
            $this->assertNull($vm->failure);
            $this->assertSame('18.0 0.0 5.0 0.0', implode(' ', array_map([Format::class, 'syntax'], $vm->o)), 'widths from hmtx; missing glyph: .notdef width');
            $this->assertSame(['font substituted: Helvetica (drawn with sans.ttf)'], array_values($vm->warnings));

            // "Times-Roman" is a base font even though "Roman" is also a CMap name
            $vm = new Interpreter(new NullDevice(), fontResources: new FontResources([FontResources::BUNDLED . '/cmap'],
                ['Adobe-Japan1' => new CidSubstitute($dir . '/sans.ttf', FontResources::BUNDLED . '/cid2unicode/Adobe-Japan1.bin.gz')],
                families: ['serif' => [$dir . '/sans.ttf']]));
            $vm->run('/Times-Roman findfont /FontType get /KozMinPr6N-Regular-90ms-RKSJ-H findfont /FontType get');
            $this->assertSame('42 0', implode(' ', array_map([Format::class, 'syntax'], $vm->o)), 'base font, then a composite font');

            $eps = EpsFile::fromString("%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 100 100\n/Helvetica findfont 20.48 scalefont setfont 10 10 moveto (A) show\n");
            $c = Fixtures::pdfStream((new EpsToPdf(fontResources: $res))->convert($eps)->pdf);
            $this->assertTrue(str_contains($c, "10 10 m\n20.24 10 l\n"), 'outline at the current point: ' . $c);
        } finally {
            self::removeDir($dir);
        }
    }

    public function testCompressedCMapsAndTables(): void
    {
        $dir = self::tempDir();
        try {
            file_put_contents($dir . '/Test-H.gz', gzencode("%!PS\n/CIDInit /ProcSet findresource begin 12 dict begin begincmap\n"
                . "/CMapName /Test-H def 1 begincodespacerange <00> <FF> endcodespacerange 1 begincidchar <41> 34 endcidchar\n"
                . "endcmap CMapName currentdict /CMap defineresource pop end end\n"));
            file_put_contents($dir . '/table.bin.gz', gzencode('CIDU' . pack('N', 35) . str_repeat("\0\0\0\0", 34) . pack('N', 0x41)));
            file_put_contents($dir . '/font.ttf', Fixtures::ttf());
            $res = new FontResources([$dir], ['Adobe-Japan1' => new CidSubstitute($dir . '/font.ttf', $dir . '/table.bin.gz')]);
            $this->assertTrue(str_contains((string) $res->cmapSource('Test-H'), '/CMapName /Test-H'), 'gzip-compressed CMap');
            $this->assertSame(1, $res->cidSubstitute('Adobe-Japan1')?->glyph(34), 'CID 34 → U+0041 → glyph 1');

            $vm = new Interpreter(new NullDevice(), fontResources: $res);
            $vm->run('/Missing-Test-H findfont 20.48 scalefont setfont (A) stringwidth');
            $this->assertSame('11.0 0.0', implode(' ', array_map([Format::class, 'syntax'], $vm->o)));
        } finally {
            self::removeDir($dir);
        }
    }

    public function testBundledResources(): void
    {
        $res = FontResources::default();
        $this->assertTrue(str_contains((string) $res->cmapSource('90ms-RKSJ-H'), '/CMapName /90ms-RKSJ-H'), 'bundled CMap');
        $this->assertTrue(str_contains((string) $res->cmapSource('Identity-H'), '/CMapName /Identity-H'), 'bundled Identity CMap');
        $this->assertTrue(is_file(FontResources::BUNDLED . '/LICENSE-cmap-resources.md'), 'license of the CMaps');
    }
}
