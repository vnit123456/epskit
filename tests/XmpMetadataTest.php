<?php

declare(strict_types=1);

namespace Epskit\Tests;

use Epskit\EpskitException;
use Epskit\Photoshop\ImageResources;
use Epskit\Render\ImageSize;
use Epskit\Render\PdfRenderer;
use Epskit\Thumbnailer;
use Epskit\XmpMetadata;

final class XmpMetadataTest extends TestCase
{
    /** A document packet as Illustrator writes it: a title, an attribute property, a thumbnail and history. */
    private const SOURCE = '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
        . '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:xmp="http://ns.adobe.com/xap/1.0/"'
        . ' xmlns:xmpGImg="http://ns.adobe.com/xap/1.0/g/img/" xmlns:xmpMM="http://ns.adobe.com/xap/1.0/mm/" xmp:CreateDate="2018-07-03T19:32:34">'
        . '<dc:title><rdf:Alt><rdf:li xml:lang="x-default">Old title</rdf:li></rdf:Alt></dc:title>'
        . '<dc:format>application/postscript</dc:format>'
        . '<xmp:Thumbnails><rdf:Alt><rdf:li rdf:parseType="Resource"><xmpGImg:image>QUJD</xmpGImg:image></rdf:li></rdf:Alt></xmp:Thumbnails>'
        . '<xmpMM:History><rdf:Seq><rdf:li>saved</rdf:li></rdf:Seq></xmpMM:History>'
        . '</rdf:Description></rdf:RDF></x:xmpmeta>';

    public function testFields(): void
    {
        $this->assertNull(XmpMetadata::packet([]), 'nothing to write');
        $p = (string) XmpMetadata::packet(['title' => 'Tiêu đề', 'creator' => ['A', 'B'], 'keywords' => ['k1', 'k2'], 'assetId' => 'A-001', 'rating' => 3]);
        $this->assertTrue(str_starts_with($p, '<?xpacket begin="') && str_ends_with($p, '<?xpacket end="r"?>'), 'a whole packet');
        $this->assertTrue(str_contains($p, '<dc:title><rdf:Alt><rdf:li xml:lang="x-default">Tiêu đề</rdf:li></rdf:Alt></dc:title>'), $p);
        $this->assertTrue(str_contains($p, '<dc:creator><rdf:Seq><rdf:li>A</rdf:li><rdf:li>B</rdf:li></rdf:Seq></dc:creator>'), 'creator: ordered list');
        $this->assertTrue(str_contains($p, '<dc:subject><rdf:Bag><rdf:li>k1</rdf:li><rdf:li>k2</rdf:li></rdf:Bag></dc:subject>'), 'keywords: bag');
        $this->assertTrue(str_contains($p, '<epskit:assetId>A-001</epskit:assetId>') && str_contains($p, 'xmlns:epskit="urn:epskit:xmp:1.0/"'), 'own names');
        $this->assertTrue(str_contains($p, '<xmp:Rating>3</xmp:Rating>'));
        $this->assertTrue(str_contains((string) XmpMetadata::packet(['title' => 'a < b & "c"']), 'a &lt; b &amp; "c"'), 'escaped');

        $this->assertThrows(EpskitException::class, static fn () => XmpMetadata::packet(['bad name' => 'x']), 'names');
        $this->assertThrows(EpskitException::class, static fn () => XmpMetadata::packet(['title' => "\xFF\xFE"]), 'UTF-8');
        $this->assertThrows(EpskitException::class, static fn () => XmpMetadata::packet(['title' => ['nested' => ['x']]]), 'text');
        $this->assertThrows(EpskitException::class, static fn () => XmpMetadata::packet(['description' => str_repeat('x', 70_000)]), 'too large');
    }

    public function testCopiedFromTheSource(): void
    {
        $p = (string) XmpMetadata::packet(['title' => 'New title'], self::SOURCE);
        $this->assertTrue(str_contains($p, 'New title') && !str_contains($p, 'Old title'), 'the given title replaces the document\'s');
        $this->assertSame(1, substr_count($p, '<dc:title>'));
        $this->assertTrue(str_contains($p, 'xmp:CreateDate="2018-07-03T19:32:34"') && str_contains($p, 'application/postscript'), 'the rest is kept');
        $this->assertTrue(!str_contains($p, 'QUJD') && !str_contains($p, 'History'), 'no thumbnails, no history');
        $p = (string) XmpMetadata::packet(['created' => '2020-01-01'], self::SOURCE);
        $this->assertTrue(str_contains($p, '<xmp:CreateDate>2020-01-01</xmp:CreateDate>') && !str_contains($p, '2018-07-03'), 'attribute form replaced');

        $this->assertSame(1, substr_count((string) XmpMetadata::packet([], self::SOURCE), '<dc:format>'), 'copied alone');
        $this->assertNull(XmpMetadata::packet([], '<x:xmpmeta>not xml'), 'unreadable packet: nothing');
        $doctype = '<!DOCTYPE x [<!ENTITY e "boom">]>' . str_replace('Old title', '&e;', self::SOURCE);
        $this->assertNull(XmpMetadata::packet([], $doctype), 'no DTD, no entities');
        // a large document packet keeps its essential parts only
        $big = str_replace('<dc:format>', '<xmpMM:Extra>' . str_repeat('x', 80_000) . '</xmpMM:Extra><dc:format>', self::SOURCE);
        $p = (string) XmpMetadata::packet(['title' => 'T'], $big);
        $this->assertTrue(strlen($p) < XmpMetadata::MAX_BYTES && str_contains($p, 'application/postscript') && str_contains($p, '>T<'), 'trimmed');
    }

    public function testFound(): void
    {
        $ps = "%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 1 1\n" . self::SOURCE . "\n<x:xmpmeta>placed image</x:xmpmeta>\n";
        $this->assertSame(self::SOURCE, XmpMetadata::find($ps), 'the first packet');
        $this->assertNull(XmpMetadata::find("%!PS-Adobe-3.0\n"));
        // Photoshop keeps it in its image resources (1060)
        $photoshop = Fixtures::ps(['BoundingBox' => '0 0 1 1'], Fixtures::photoshopBlock(Fixtures::imageResources([1060 => self::SOURCE])));
        $this->assertSame(self::SOURCE, ImageResources::fromPostScript($photoshop)?->get(1060));
        $this->assertSame(self::SOURCE, XmpMetadata::find($photoshop), 'Photoshop resource');
        $file = tempnam(sys_get_temp_dir(), 'epk');
        try {
            file_put_contents($file, "%PDF-1.7\n" . str_repeat('x', 3 << 20) . self::SOURCE . "\n");
            $this->assertSame(self::SOURCE, XmpMetadata::findInFile($file), 'found past the first blocks');
        } finally {
            @unlink($file);
        }
    }

    public function testEmbedded(): void
    {
        $this->requireGd();
        $packet = (string) XmpMetadata::packet(['title' => 'T1']);
        $im = imagecreatetruecolor(4, 3);
        ob_start();
        imagejpeg($im);
        $jpeg = ImageSize::tagResolution((string) ob_get_clean(), 72);
        $out = ImageSize::embedXmp($jpeg, $packet);
        $this->assertSame("\xFF\xE0", substr($out, 2, 2), 'JFIF stays first');
        $app0 = 4 + unpack('n', $out, 4)[1];
        $this->assertSame("\xFF\xE1", substr($out, $app0, 2), 'XMP right after it');
        $this->assertSame("http://ns.adobe.com/xap/1.0/\0", substr($out, $app0 + 4, 29));
        $again = ImageSize::embedXmp($out, (string) XmpMetadata::packet(['title' => 'T2']));
        $this->assertTrue(substr_count($again, 'http://ns.adobe.com/xap/1.0/' . "\0") === 1 && str_contains($again, 'T2') && !str_contains($again, 'T1'), 'replaced');
        $this->assertSame([4, 3], array_slice(getimagesizefromstring($again) ?: [], 0, 2), 'still a JPEG');

        ob_start();
        imagepng($im);
        $png = ImageSize::embedXmp((string) ob_get_clean(), $packet);
        $this->assertTrue(str_contains($png, "iTXtXML:com.adobe.xmp\0\0\0\0\0") && strpos($png, 'iTXt') < strpos($png, 'IDAT'), 'iTXt before the image data');
        $this->assertTrue(imagecreatefromstring($png) !== false, 'still a PNG');
    }

    public function testThumbnailOptions(): void
    {
        $this->requireGd();
        $renderer = new class () implements PdfRenderer {
            public function render(string $pdf, float $dpi = 160.0, string $format = self::PNG, int $page = 1, int $quality = 90,
                ?int $maxWidth = null, ?int $maxHeight = null, float $sharpen = 0.0): string
            {
                ob_start();
                imagepng(imagecreatetruecolor(2, 2));

                return (string) ob_get_clean();
            }

            public function renderFile(string $path, float $dpi = 160.0, string $format = self::PNG, int $page = 1, int $quality = 90,
                ?int $maxWidth = null, ?int $maxHeight = null, float $sharpen = 0.0): string
            {
                return $this->render('');
            }
        };
        // as in Illustrator's files, the packet sits where the PostScript program does not run it (here a comment)
        $eps = "%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 2 2\n%%EndComments\n% " . self::SOURCE . "\n0 0 2 2 rectfill\n%%EOF\n";
        $t = new Thumbnailer($renderer);
        $this->assertTrue(!str_contains($t->fromString($eps)->image, 'iTXt'), 'no metadata unless asked');
        $img = $t->fromString($eps, metadata: ['title' => 'Given'], copyMetadata: true)->image;
        $this->assertTrue(str_contains($img, 'Given') && str_contains($img, '2018-07-03T19:32:34'), 'given fields over the copied packet');
        $this->assertTrue(!str_contains($t->fromString($eps, metadata: ['title' => 'Given'])->image, '2018-07-03'), 'not copied unless asked');
    }
}
