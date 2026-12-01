<?php

declare(strict_types=1);

namespace Epskit\Tests;

use Epskit\DscComments;

final class DscTest extends TestCase
{
    public function testHeaderValuesAndContinuations(): void
    {
        $ps = "%!PS-Adobe-3.0 EPSF-3.0\r\n%%Creator: Some App 1.0\r\n%%BoundingBox: 0 0 35 31\r\n"
            . "%%HiResBoundingBox: 0.5 0 34.75 30.9\r\n%%LanguageLevel: 2\r\n%AI8_CreatorVersion: 23.0.1\r\n"
            . "%%DocumentNeededResources: procset Foo 1.0 0\r\n%%+ font Bar-Regular\r\n%%Creator: ignored duplicate\r\n"
            . "%%EndComments\r\n%%Title: not in header\r\n";
        $d = DscComments::parse($ps);
        $this->assertSame('Some App 1.0', $d->creator());
        $this->assertSame(2, $d->languageLevel());
        $this->assertSame('23.0.1', $d->get('AI8_CreatorVersion'));
        $this->assertSame('procset Foo 1.0 0 font Bar-Regular', $d->get('DocumentNeededResources'));
        $this->assertSame([0.5, 0.0, 34.75, 30.9], $d->boundingBox());
        $this->assertNull($d->get('Title'));
        $this->assertTrue($d->isEpsf());
    }

    public function testAtendAndClassicMacLineEndings(): void
    {
        $ps = "%!PS-Adobe-3.0 EPSF-3.0\r%%BoundingBox: (atend)\r%%Pages: (atend)\r%%EndComments\rshowpage\r"
            . "%%Trailer\r%%BoundingBox: 1 2 3 4\r%%Pages: 1\r%%EOF\r";
        $d = DscComments::parse($ps);
        $this->assertSame([1.0, 2.0, 3.0, 4.0], $d->boundingBox());
        $this->assertSame('1', $d->get('Pages'));
    }

    public function testHeaderEndsAtFirstNonCommentLine(): void
    {
        $d = DscComments::parse("%!PS-Adobe-2.0\n%%Creator: x\n/foo 1 def\n%%BoundingBox: 0 0 1 1\n");
        $this->assertSame('x', $d->creator());
        $this->assertNull($d->boundingBox());
        $this->assertTrue(!$d->isEpsf(), 'not EPSF');
    }
}
