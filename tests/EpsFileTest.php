<?php

declare(strict_types=1);

namespace Epskit\Tests;

use Epskit\EpsFile;
use Epskit\EpskitException;

final class EpsFileTest extends TestCase
{
    public function testDosEpsSections(): void
    {
        $ps = Fixtures::ps(['Creator' => 'unit test']);
        $tiff = Fixtures::tiff(2, 2, 1, 8, 1, "\x00\x00\x00\x00");
        $wmf = "\xD7\xCD\xC6\x9A" . str_repeat("\0", 30);
        $eps = EpsFile::fromString(Fixtures::dosEps($ps, $tiff, $wmf));
        $this->assertSame($ps, $eps->postScript());
        $this->assertSame($tiff, $eps->dosTiff());
        $this->assertSame($wmf, $eps->dosWmf());
        $this->assertSame(30, $eps->dosHeader()?->psOffset);
        $this->assertSame('unit test', $eps->dsc()->creator());
        $this->assertTrue($eps->isEpsf());
    }

    public function testPlainPostScriptAndPrefixedSignature(): void
    {
        $ps = Fixtures::ps();
        $eps = EpsFile::fromString($ps);
        $this->assertNull($eps->dosHeader());
        $this->assertNull($eps->dosTiff());
        $this->assertSame($ps, $eps->postScript());

        $prefixed = EpsFile::fromString("\x04" . $ps);
        $this->assertSame($ps, $prefixed->postScript());
    }

    public function testRejectsNonEps(): void
    {
        $this->assertThrows(EpskitException::class, fn () => EpsFile::fromString('%PDF-1.7 ...'), 'Not an EPS');
        $this->assertThrows(EpskitException::class, fn () => EpsFile::fromString("\xC5\xD0\xD3\xC6\x1E\0"), 'truncated');
        $bad = "\xC5\xD0\xD3\xC6" . pack('VVVVVVv', 5000, 10, 0, 0, 0, 0, 0xFFFF) . 'x';
        $this->assertThrows(EpskitException::class, fn () => EpsFile::fromString($bad), 'invalid PostScript section');
        $this->assertThrows(EpskitException::class, fn () => EpsFile::fromFile(__DIR__ . '/does-not-exist.eps'), 'Cannot read');
    }

    public function testPreviewOffsetsOutsideTheFileAreIgnored(): void
    {
        $ps = Fixtures::ps();
        $data = "\xC5\xD0\xD3\xC6" . pack('VVVVVVv', 30, strlen($ps), 0, 0, 999999, 100, 0xFFFF) . $ps;
        $eps = EpsFile::fromString($data);
        $this->assertNull($eps->dosTiff());
    }
}
