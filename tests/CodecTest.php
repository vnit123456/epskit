<?php

declare(strict_types=1);

namespace Epskit\Tests;

use Epskit\Codec\Ascii85;
use Epskit\Codec\AsciiHex;
use Epskit\Codec\Lzw;
use Epskit\Codec\PackBits;
use Epskit\EpskitException;

final class CodecTest extends TestCase
{
    public function testAscii85KnownVector(): void
    {
        $this->assertSame('Man ', Ascii85::decode('9jqo^~>'));
        $this->assertSame('Man ', Ascii85::decode("<~9j\r\nqo^~>"));
    }

    public function testAscii85ZerosAndPartialGroups(): void
    {
        $this->assertSame("\0\0\0\0\0\0\0\0", Ascii85::decode('zz~>'));
        foreach (['', 'a', 'ab', 'abc', 'abcd', "abcd\0\0\0\0e", random_bytes(1001)] as $s) {
            $this->assertSame($s, Ascii85::decode(Ascii85::encode($s)), 'round trip of ' . strlen($s) . ' bytes');
        }
    }

    public function testAscii85ReportsEndOffset(): void
    {
        $data = 'xx9jqo^~>rest';
        $this->assertSame('Man ', Ascii85::decode($data, 2, $end));
        $this->assertSame(9, $end);
    }

    public function testAscii85RejectsBadInput(): void
    {
        $this->assertThrows(EpskitException::class, fn () => Ascii85::decode('9jqv^~>'), 'invalid character');
        $this->assertThrows(EpskitException::class, fn () => Ascii85::decode('9jqo^9~>'), 'single character');
        $this->assertThrows(EpskitException::class, fn () => Ascii85::decode('s8W-"~>'), 'out of range');
    }

    public function testAsciiHexCountWithWhitespace(): void
    {
        $this->assertSame("\x01\xAB\xFF", AsciiHex::decodeCount("..01 a\r\nB\tff00", 2, 3));
        $this->assertThrows(EpskitException::class, fn () => AsciiHex::decodeCount('0102', 0, 3), 'ends early');
        $this->assertThrows(EpskitException::class, fn () => AsciiHex::decodeCount('01zz', 0, 2), '1 of 2 bytes');
    }

    public function testPackBitsSpecificationExample(): void
    {
        $in = hex2bin('FEAA0280002AFDAA0380002A22F7AA');
        $out = hex2bin('AAAAAA80002AAAAAAAAA80002A22AAAAAAAAAAAAAAAAAAAA');
        $this->assertSame($out, PackBits::decode($in, 24));
        $this->assertThrows(EpskitException::class, fn () => PackBits::decode("\x05ab", 10));
    }

    public function testLzwKnownVector(): void
    {
        // "-----A---B" encodes to codes 256 45 258 258 65 259 66 257 (9-bit, MSB first).
        $this->assertSame('-----A---B', Lzw::decode(hex2bin('800B6050220C0C8501')));
    }

    public function testLzwRoundTripAcrossCodeWidths(): void
    {
        mt_srand(7);
        $random = '';
        for ($i = 0; $i < 6000; $i++) {
            $random .= chr(mt_rand(0, 255));
        }
        $samples = ['TOBEORNOTTOBEORTOBEORNOT', str_repeat('ab', 5000), $random, str_repeat("\0", 70000)];
        foreach ($samples as $s) {
            $this->assertSame($s, Lzw::decode(Fixtures::lzwEncode($s)), 'LZW round trip of ' . strlen($s) . ' bytes');
        }
    }

    public function testLzwOutputLimit(): void
    {
        $this->assertThrows(EpskitException::class, fn () => Lzw::decode(Fixtures::lzwEncode(str_repeat('x', 5000)), true, 100), 'allowed size');
    }
}
