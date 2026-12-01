<?php

declare(strict_types=1);

namespace Epskit\Tests;

use Epskit\Epskit;
use Epskit\EpsFile;
use Epskit\EpskitException;
use Epskit\EpsToPdf;
use Epskit\Guard;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\Limits;
use Epskit\PostScript\NullDevice;
use Epskit\Render\ImageSize;
use Epskit\Render\PdfRenderer;

/** Failures never take the application down: they end as an EpskitException or a failed result. */
final class GuardTest extends TestCase
{
    public function testErrorsBecomeEpskitExceptions(): void
    {
        $this->assertThrows(EpskitException::class, static fn () => Guard::run(static fn () => strlen([])), 'internal error: TypeError');
        try {
            Guard::run(static fn () => intdiv(1, 0));
        } catch (\Exception $e) { // what an application catching Exception gets
            $this->assertTrue($e instanceof EpskitException && $e->getPrevious() instanceof \DivisionByZeroError, get_class($e));
        }

        // a renderer failing with a PHP error inside Epskit
        $broken = new class () implements PdfRenderer {
            public function render(string $pdf, float $dpi = 160.0, string $format = self::PNG, int $page = 1, int $quality = 90,
                ?int $maxWidth = null, ?int $maxHeight = null, float $sharpen = 0.0): string
            {
                return str_repeat('x', -1); // ValueError
            }

            public function renderFile(string $path, float $dpi = 160.0, string $format = self::PNG, int $page = 1, int $quality = 90,
                ?int $maxWidth = null, ?int $maxHeight = null, float $sharpen = 0.0): string
            {
                return str_repeat('x', -1);
            }
        };
        $eps = "%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 10 10\n0 0 10 10 rectfill\n";
        $this->assertThrows(EpskitException::class, static fn () => (new Epskit($broken))->convertThumbnail($eps), 'ValueError');
    }

    public function testWarningsDoNotReachTheApplicationHandler(): void
    {
        set_error_handler(static function (): bool {
            throw new \RuntimeException('application handler reached');
        });
        try {
            $value = Guard::run(static function (): int {
                trigger_error('something odd', E_USER_WARNING);

                return 42;
            }, $notices);
            $this->assertSame(42, $value);
            $this->assertTrue(count($notices) === 1 && str_contains($notices[0], 'something odd'), json_encode($notices));
        } finally {
            restore_error_handler();
        }
    }

    public function testRunawayRecursionEndsAsAPostScriptError(): void
    {
        // a Type 3 glyph that shows itself: nested procedure calls are limited
        $vm = new Interpreter(new NullDevice());
        $vm->run('/F 8 dict dup begin /FontType 3 def /FontMatrix [1 0 0 1 0 0] def /FontBBox [0 0 1 1] def
            /Encoding 256 array def Encoding 65 /A put /BuildChar { pop pop 1 0 setcharwidth 0 0 moveto (A) show } def
            end definefont setfont 0 0 moveto (A) show');
        $this->assertSame('limitcheck', $vm->failure['error'] ?? null, json_encode($vm->failure));

        // deeply nested arrays and procedures
        $vm = new Interpreter(new NullDevice());
        $vm->run('/p {} def 20000 { [ /p load ] cvx /p exch def } repeat /p load bind pop');
        $this->assertNull($vm->failure, 'bind on 20000 nested procedures');
        $r = (new EpsToPdf())->convert(EpsFile::fromString("%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 10 10\n"
            . "/a [true] def 20000 { [ a ] /a exch def } repeat\n"
            . "<< /ShadingType 2 /ColorSpace /DeviceGray /Coords [0 0 10 0] /Extend a\n"
            . "   /Function << /FunctionType 2 /Domain [0 1] /C0 [0] /C1 [1] /N 1 >> >> shfill\n"));
        $this->assertTrue($r->complete, 'nested array written without deep recursion');
    }

    public function testDecompressionBombsStop(): void
    {
        // ~80 KB of Flate data that would expand to 80 MB, and RunLength data expanding 64 times
        $ctx = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9]);
        $flate = '';
        $zeros = str_repeat("\0", 1 << 20);
        for ($i = 0; $i < 80; $i++) {
            $flate .= deflate_add($ctx, $zeros, ZLIB_NO_FLUSH);
        }
        $flate .= deflate_add($ctx, '', ZLIB_FINISH);
        $runLength = str_repeat("\x81\x00", 600_000) . "\x80";
        foreach (['FlateDecode' => $flate, 'RunLengthDecode' => $runLength] as $filter => $data) {
            $vm = new Interpreter(new NullDevice(), new Limits(memoryBytes: memory_get_usage() + (48 << 20)));
            $vm->run('<' . bin2hex($data) . "> /$filter filter 10 string readstring");
            $this->assertSame('limitcheck', $vm->failure['error'] ?? null, $filter . ': ' . json_encode($vm->failure));
        }
        // an image header asking for far more samples than the memory left
        $vm = new Interpreter(new NullDevice(), new Limits(memoryBytes: memory_get_usage() + (48 << 20)));
        $vm->run('20000 20000 8 [20000 0 0 20000 0 0] {(x)} image');
        $this->assertSame('limitcheck', $vm->failure['error'] ?? null, 'image: ' . json_encode($vm->failure));
        // the same size as JPEG data: passed on to the renderer as it is, nothing is decoded here
        $vm = new Interpreter(new NullDevice(), new Limits(memoryBytes: memory_get_usage() + (48 << 20)));
        $vm->run('/DeviceRGB setcolorspace << /ImageType 1 /Width 20000 /Height 10000 /BitsPerComponent 8 /Decode [0 1 0 1 0 1] '
            . '/ImageMatrix [20000 0 0 10000 0 0] /DataSource <' . bin2hex(Fixtures::jpeg(8, 8, 200, 0, 0)) . '> /DCTDecode filter >> image');
        $this->assertNull($vm->failure, 'JPEG image: ' . json_encode($vm->failure));
    }

    public function testLimitsFollowPhpIni(): void
    {
        $this->assertSame([134217728, 1073741824, 524288, -1, 1000], array_map([Limits::class, 'bytes'], ['128M', '1G', '512k', '-1', '1000']));
        $saved = ini_get('max_execution_time');
        try {
            ini_set('max_execution_time', '10');
            $_SERVER['REQUEST_TIME_FLOAT'] ??= microtime(true);
            $left = Limits::secondsLeft();
            $this->assertTrue($left !== null && $left <= 10.0, 'seconds left under max_execution_time');
            $this->assertTrue((new Limits())->seconds <= max(1.0, $left - 2.9), 'interpreter stops before PHP does');
        } finally {
            ini_set('max_execution_time', (string) $saved);
        }
        $this->assertSame(5.0, (new Limits(seconds: 5.0))->seconds, 'explicit values are kept');
        if (Limits::memoryLeft() !== null) {
            $this->assertThrows(EpskitException::class, static fn () => ImageSize::ensureMemory(PHP_INT_MAX >> 1, 100000, 100000), 'memory_limit');
            $this->assertTrue((new Limits())->memoryBytes <= memory_get_usage() + Limits::memoryLeft(), 'interpreter memory limit below memory_limit');
        }
    }
}
