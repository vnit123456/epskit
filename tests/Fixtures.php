<?php

declare(strict_types=1);

namespace Epskit\Tests;

use Epskit\Codec\Ascii85;

/**
 * Builds small synthetic test files in memory (no real-world sample files are stored in the repository).
 */
final class Fixtures
{
    /**
     * A single-IFD TIFF.
     *
     * @param array{order?: string, compression?: int, predictor?: int, extra?: list<int>, colormap?: list<int>, rowsPerStrip?: int, inkset?: int} $opt
     */
    public static function tiff(int $w, int $h, int $spp, int $bps, int $photometric, string $data, array $opt = []): string
    {
        $le = ($opt['order'] ?? 'II') === 'II';
        $u16 = $le ? 'v' : 'n';
        $u32 = $le ? 'V' : 'N';
        $compression = $opt['compression'] ?? 1;
        $predictor = $opt['predictor'] ?? 1;
        $rowBytes = intdiv($w * $spp * $bps + 7, 8);
        $rowsPerStrip = $opt['rowsPerStrip'] ?? $h;

        $strips = [];
        for ($y = 0; $y < $h; $y += $rowsPerStrip) {
            $chunk = substr($data, $y * $rowBytes, min($rowsPerStrip, $h - $y) * $rowBytes);
            if ($predictor === 2) {
                $chunk = self::applyPredictor($chunk, $rowBytes, $spp);
            }
            $strips[] = match ($compression) {
                1 => $chunk,
                5 => self::lzwEncode($chunk),
                32773 => self::packBits($chunk),
            };
        }

        // Layout: header (8) | strip data | out-of-line values | IFD
        $body = '';
        $offsets = [];
        foreach ($strips as $s) {
            $offsets[] = 8 + strlen($body);
            $body .= $s;
        }
        $entries = [
            256 => [4, [$w]],
            257 => [4, [$h]],
            258 => [3, array_fill(0, $spp, $bps)],
            259 => [3, [$compression]],
            262 => [3, [$photometric]],
            273 => [4, $offsets],
            277 => [3, [$spp]],
            278 => [4, [$rowsPerStrip]],
            279 => [4, array_map('strlen', $strips)],
        ];
        if ($predictor !== 1) {
            $entries[317] = [3, [$predictor]];
        }
        if (isset($opt['extra'])) {
            $entries[338] = [3, $opt['extra']];
        }
        if (isset($opt['colormap'])) {
            $entries[320] = [3, $opt['colormap']];
        }
        if (isset($opt['inkset'])) {
            $entries[332] = [3, [$opt['inkset']]];
        }
        ksort($entries);

        $extra = '';
        $extraBase = 8 + strlen($body);
        $ifdEntries = '';
        foreach ($entries as $tag => [$type, $values]) {
            $fmt = $type === 3 ? $u16 : $u32;
            $packed = pack($fmt . '*', ...$values);
            if (strlen($packed) <= 4) {
                $valueField = str_pad($packed, 4, "\0");
            } else {
                $valueField = pack($u32, $extraBase + strlen($extra));
                $extra .= $packed . (strlen($packed) % 2 ? "\0" : '');
            }
            $ifdEntries .= pack($u16 . $u16 . $u32, $tag, $type, count($values)) . $valueField;
        }
        $ifdOffset = $extraBase + strlen($extra);
        $header = ($le ? 'II' : 'MM') . pack($u16, 42) . pack($u32, $ifdOffset);

        return $header . $body . $extra . pack($u16, count($entries)) . $ifdEntries . pack($u32, 0);
    }

    /** Wraps a PostScript section and optional previews in a DOS EPS binary header. */
    public static function dosEps(string $ps, ?string $tiff = null, ?string $wmf = null): string
    {
        $psOff = 30;
        $wmfOff = $wmf !== null ? $psOff + strlen($ps) : 0;
        $tifOff = $tiff !== null ? $psOff + strlen($ps) + strlen($wmf ?? '') : 0;

        return "\xC5\xD0\xD3\xC6" . pack('VVVVVVv', $psOff, strlen($ps), $wmfOff, strlen($wmf ?? ''), $tifOff, strlen($tiff ?? ''), 0xFFFF)
            . $ps . ($wmf ?? '') . ($tiff ?? '');
    }

    /** A small EPS PostScript section with the given header comments and body. */
    public static function ps(array $comments = [], string $body = '', string $eol = "\n"): string
    {
        $lines = ['%!PS-Adobe-3.0 EPSF-3.0'];
        foreach ($comments + ['BoundingBox' => '0 0 100 50'] as $k => $v) {
            $lines[] = '%%' . $k . ': ' . $v;
        }
        $lines[] = '%%EndComments';
        $lines[] = $body;
        $lines[] = 'showpage';
        $lines[] = '%%EOF';

        return implode($eol, $lines) . $eol;
    }

    /** A JPEG of a single color (needs GD). */
    public static function jpeg(int $w, int $h, int $r, int $g, int $b): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, $r, $g, $b));
        ob_start();
        imagejpeg($im, null, 95);

        return (string) ob_get_clean();
    }

    /**
     * An XMP packet with thumbnails, base64 wrapped with "&#xA;" like Illustrator writes it.
     *
     * @param list<array{int, int, string}> $thumbs [width, height, jpeg]
     */
    public static function xmp(array $thumbs, bool $attributeForm = false): string
    {
        $items = '';
        foreach ($thumbs as [$w, $h, $jpeg]) {
            $b64 = implode('&#xA;', str_split(base64_encode($jpeg), 76));
            $items .= $attributeForm
                ? "<rdf:li xmpGImg:width=\"$w\" xmpGImg:height=\"$h\" xmpGImg:format=\"JPEG\" xmpGImg:image=\"$b64\"/>\n"
                : "<rdf:li rdf:parseType=\"Resource\">\n<xmpGImg:width>$w</xmpGImg:width>\n<xmpGImg:height>$h</xmpGImg:height>\n"
                . "<xmpGImg:format>JPEG</xmpGImg:format>\n<xmpGImg:image>$b64</xmpGImg:image>\n</rdf:li>\n";
        }

        return "<?xpacket begin=\"\xEF\xBB\xBF\" id=\"W5M0MpCehiHzreSzNTczkc9d\"?>\n"
            . "<x:xmpmeta xmlns:x=\"adobe:ns:meta/\">\n<rdf:RDF xmlns:rdf=\"http://www.w3.org/1999/02/22-rdf-syntax-ns#\">\n"
            . "<rdf:Description rdf:about=\"\" xmlns:xmp=\"http://ns.adobe.com/xap/1.0/\" xmlns:xmpGImg=\"http://ns.adobe.com/xap/1.0/g/img/\">\n"
            . "<dc:title><rdf:Alt><rdf:li xml:lang=\"x-default\">t</rdf:li></rdf:Alt></dc:title>\n"
            . "<xmp:Thumbnails>\n<rdf:Alt>\n" . $items . "</rdf:Alt>\n</xmp:Thumbnails>\n"
            . "</rdf:Description>\n</rdf:RDF>\n</x:xmpmeta>\n<?xpacket end=\"w\"?>";
    }

    /** Binary Photoshop image resources. @param array<int, string> $resources */
    public static function imageResources(array $resources): string
    {
        $out = '';
        foreach ($resources as $id => $data) {
            $out .= '8BIM' . pack('n', $id) . "\0\0" . pack('N', strlen($data)) . $data . (strlen($data) % 2 ? "\0" : '');
        }

        return $out;
    }

    /** A JPEG thumbnail resource (1036) payload: 28-byte header + JPEG. */
    public static function thumbnailResource(int $w, int $h, string $jpeg): string
    {
        $wb = intdiv($w * 24 + 31, 32) * 4;

        return pack('NNNNNNnn', 1, $w, $h, $wb, $wb * $h, strlen($jpeg), 24, 1) . $jpeg;
    }

    /** A %BeginPhotoshop block in hexadecimal comment lines. */
    public static function photoshopBlock(string $resources, string $eol = "\n"): string
    {
        $lines = ['%BeginPhotoshop: ' . strlen($resources)];
        foreach (str_split(strtoupper(bin2hex($resources)), 64) as $chunk) {
            $lines[] = '% ' . $chunk;
        }
        $lines[] = '%EndPhotoshop';

        return implode($eol, $lines);
    }

    /**
     * A Photoshop-style EPS whose image is line-interleaved raw data, or a JPEG stream.
     *
     * @param string $transport 'hex' | 'binary' | 'a85' | 'jpeg-a85' | 'jpeg-binary'
     * @param string $data line-interleaved raw data (or the JPEG stream for jpeg-*)
     */
    public static function photoshopEps(int $cols, int $rows, int $depth, int $mode, int $pad, int $block, string $transport, string $data, string $extraHeader = '', string $eol = "\r\n"): string
    {
        $encoding = ['binary' => 1, 'hex' => 2, 'a85' => 7, 'jpeg-a85' => 6, 'jpeg-binary' => 3][$transport];
        $reader = match ($transport) {
            'hex' => '/rawreaddata {currentfile exch readhexstring pop} def',
            'binary' => '/rawreaddata {currentfile exch readstring pop} def',
            'a85' => '/rawreaddata {decodeFile exch readstring pop} def /decodeFile currentfile /ASCII85Decode filter def',
            'jpeg-a85' => '/DataSource currentfile /ASCII85Decode filter /DCTDecode filter def',
            'jpeg-binary' => '/DataSource currentfile /DCTDecode filter def',
        };
        $payload = match ($transport) {
            'hex' => implode($eol, str_split(strtoupper(bin2hex($data)), 64)),
            'binary', 'jpeg-binary' => $data,
            'a85', 'jpeg-a85' => str_replace("\n", $eol, Ascii85::encode($data)),
        };
        $dataLine = 'beginimage' . $eol;
        $binaryCount = strlen($dataLine) + strlen($payload) + strlen($eol);
        $lines = [
            '%!PS-Adobe-3.0 EPSF-3.0',
            '%%Creator: epskit test fixture',
            "%%BoundingBox: 0 0 $cols $rows",
            '%%EndComments',
            "%ImageData: $cols $rows $depth $mode $pad $block $encoding \"beginimage\"",
            'gsave',
            $extraHeader,
            '/beginimage {image} def',
            $reader,
            "%%BeginBinary: $binaryCount",
        ];

        return implode($eol, $lines) . $eol . $dataLine . $payload . $eol . '%%EndBinary' . $eol . 'grestore' . $eol . '%%EOF' . $eol;
    }

    /**
     * Converts pixel-interleaved 8-bit data to Photoshop line-interleaved blocks (with zero pad channels).
     */
    public static function lineInterleave(string $pixels, int $cols, int $rows, int $channels, int $pad, int $block): string
    {
        $out = '';
        for ($y = 0; $y < $rows; $y++) {
            for ($c = 0; $c < $channels + $pad; $c++) {
                $row = '';
                for ($x = 0; $x < $cols; $x++) {
                    $row .= $c < $channels ? $pixels[($y * $cols + $x) * $channels + $c] : "\x7F";
                }
                $out .= str_pad($row, $block, "\0");
            }
        }

        return $out;
    }

    /** TIFF-style LZW encoder (MSB-first codes, early change), only for tests. */
    public static function lzwEncode(string $data): string
    {
        $bits = '';
        $width = 9;
        $emit = static function (int $code) use (&$bits, &$width): void {
            $bits .= str_pad(decbin($code), $width, '0', STR_PAD_LEFT);
        };
        $reset = static function () use (&$dict, &$next, &$width): void {
            $dict = [];
            for ($i = 0; $i < 256; $i++) {
                $dict[chr($i)] = $i;
            }
            $next = 258;
            $width = 9;
        };
        $reset();
        $emit(256);
        $w = '';
        $len = strlen($data);
        for ($i = 0; $i < $len; $i++) {
            $c = $data[$i];
            if ($w === '') {
                $w = $c;
                continue;
            }
            $wc = $w . $c;
            if (isset($dict[$wc])) {
                $w = $wc;
                continue;
            }
            $emit($dict[$w]);
            $dict[$wc] = $next++;
            if ($next >= (1 << $width) && $width < 12) {
                $width++;
            }
            if ($next >= 4094) {
                $emit(256);
                $reset();
            }
            $w = $c;
        }
        if ($w !== '') {
            $emit($dict[$w]);
            $next++;
            if ($next >= (1 << $width) && $width < 12) {
                $width++;
            }
        }
        $emit(257);
        $bits = str_pad($bits, intdiv(strlen($bits) + 7, 8) * 8, '0');
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            $out .= chr(bindec($byte));
        }

        return $out;
    }

    /** PackBits encoder using literal runs and repeat runs, only for tests. */
    public static function packBits(string $data): string
    {
        $out = '';
        $len = strlen($data);
        $i = 0;
        while ($i < $len) {
            $run = 1;
            while ($i + $run < $len && $run < 128 && $data[$i + $run] === $data[$i]) {
                $run++;
            }
            if ($run >= 3) {
                $out .= chr(257 - $run) . $data[$i];
                $i += $run;
                continue;
            }
            $lit = min(128, $len - $i);
            $out .= chr($lit - 1) . substr($data, $i, $lit);
            $i += $lit;
        }

        return $out;
    }

    /**
     * A Type 1 charstring from numbers and command names, encrypted with r = 4330 and 4 leading bytes.
     *
     * @param list<int|string> $tokens e.g. [0, 500, 'hsbw', 100, 100, 'rmoveto', …, 'endchar']
     */
    public static function charstring(array $tokens): string
    {
        $ops = ['hstem' => [1], 'vstem' => [3], 'vmoveto' => [4], 'rlineto' => [5], 'hlineto' => [6], 'vlineto' => [7],
            'rrcurveto' => [8], 'closepath' => [9], 'callsubr' => [10], 'return' => [11], 'hsbw' => [13], 'endchar' => [14],
            'rmoveto' => [21], 'hmoveto' => [22], 'vhcurveto' => [30], 'hvcurveto' => [31], 'callothersubr' => [12, 16],
            'pop' => [12, 17], 'setcurrentpoint' => [12, 33], 'div' => [12, 12], 'sbw' => [12, 7]];
        $plain = '';
        foreach ($tokens as $t) {
            if (is_string($t)) {
                $plain .= implode('', array_map('chr', $ops[$t]));
            } elseif ($t >= -107 && $t <= 107) {
                $plain .= chr($t + 139);
            } elseif ($t >= 108 && $t <= 1131) {
                $plain .= chr(intdiv($t - 108, 256) + 247) . chr(($t - 108) % 256);
            } elseif ($t <= -108 && $t >= -1131) {
                $plain .= chr(intdiv(-$t - 108, 256) + 251) . chr((-$t - 108) % 256);
            } else {
                $plain .= "\xFF" . pack('N', $t & 0xFFFFFFFF);
            }
        }
        $r = 4330;
        $out = '';
        foreach (str_split("\0\0\0\0" . $plain) as $ch) {
            $c = ord($ch) ^ ($r >> 8);
            $r = (($c + $r) * 52845 + 22719) & 0xFFFF;
            $out .= chr($c);
        }

        return $out;
    }

    /**
     * PostScript that defines a small Type 1 font /TestT1: /square (a 300-unit square, width 500) and
     * /bar (drawn through a subroutine, width 250), encoded at "A" and "B".
     */
    public static function type1FontProgram(): string
    {
        $square = self::charstring([0, 500, 'hsbw', 100, 100, 'rmoveto', 300, 'hlineto', 300, 'vlineto', -300, 'hlineto', 'closepath', 'endchar']);
        $bar = self::charstring([0, 250, 'hsbw', 0, 'callsubr', 'endchar']);
        $sub = self::charstring([50, 0, 'rmoveto', 100, 'hlineto', 700, 'vlineto', -100, 'hlineto', 'closepath', 'return']);
        $hex = static fn (string $s) => '<' . strtoupper(bin2hex($s)) . '>';

        return "12 dict begin /FontType 1 def /FontName /TestT1 def /PaintType 0 def\n"
            . "/FontMatrix [0.001 0 0 0.001 0 0] def /FontBBox [0 0 500 800] def\n"
            . "/Encoding 256 array 0 1 255 {1 index exch /.notdef put} for dup 65 /square put dup 66 /bar put def\n"
            . "/Private 8 dict dup begin /lenIV 4 def /Subrs 1 array dup 0 {$hex($sub)} put def end def\n"
            . "/CharStrings 3 dict dup begin /.notdef {$hex(self::charstring([0, 0, 'hsbw', 'endchar']))} def "
            . "/square {$hex($square)} def /bar {$hex($bar)} def end def\n"
            . "currentdict end /TestT1 exch definefont pop\n";
    }

    /**
     * Self-made EPS files that paint images in many ways (all 100 × 100 pt, image in the middle on a grey
     * square). Used by the tests and by tools/compare-pdf.php through tools/make-image-samples.php.
     *
     * @return array<string, string> name => EPS
     */
    public static function imageSamples(): array
    {
        $px = static function (int $w, int $h, \Closure $f): string {
            $s = '';
            for ($y = 0; $y < $h; $y++) {
                for ($x = 0; $x < $w; $x++) {
                    $s .= $f($x, $y);
                }
            }

            return $s;
        };
        $hexRows = static fn (string $data, int $rowBytes): string => implode("\n", array_map('bin2hex', str_split($data, $rowBytes)));
        $gray = $px(16, 16, static fn ($x, $y) => chr($x * 16 + $y));
        $rgb = $px(16, 16, static fn ($x, $y) => chr($x * 16) . chr($y * 16) . chr(128));
        $cmyk = $px(16, 16, static fn ($x, $y) => chr($x * 16) . chr($y * 16) . chr(0) . chr(($x + $y) * 4));
        $index = $px(16, 16, static fn ($x, $y) => chr(($x >> 2) % 4));
        $tint = $px(16, 16, static fn ($x, $y) => chr(255 - $y * 16));
        $bits = '';
        for ($y = 0; $y < 16; $y++) {
            $bits .= ($y % 4 < 2) ? "\xF0\xF0" : "\x0F\x0F";
        }
        $planes = '';
        for ($y = 0; $y < 16; $y++) {
            foreach ([0, 1, 2] as $c) {
                $row = '';
                for ($x = 0; $x < 16; $x++) {
                    $row .= $rgb[($y * 16 + $x) * 3 + $c];
                }
                $planes .= bin2hex($row) . "\n";
            }
        }
        $gray4 = $px(8, 16, static fn ($x, $y) => chr(((2 * $x) % 16) << 4 | ((2 * $x + 1 + $y) % 16)));
        $keyed = $px(16, 16, static fn ($x, $y) => ($x + $y) % 5 === 0 ? "\xFF\xFF\xFF" : chr($x * 16) . "\x40\xC0");
        $circle = '';
        for ($y = 0; $y < 16; $y++) {
            $row = 0;
            for ($x = 0; $x < 16; $x++) {
                if (($x - 7.5) ** 2 + ($y - 7.5) ** 2 > 49) {
                    $row |= 1 << (15 - $x); // outside the circle: masked
                }
            }
            $circle .= pack('n', $row);
        }

        $place = "10 10 translate 80 80 scale\n";
        $body = [
            'gray8' => $place . "16 16 8 [16 0 0 -16 0 16] {currentfile 16 string readhexstring pop} image\n" . $hexRows($gray, 16),
            'rgb-single' => $place . "16 16 8 [16 0 0 -16 0 16] {currentfile 48 string readhexstring pop} false 3 colorimage\n" . $hexRows($rgb, 48),
            'rgb-multi' => $place . "16 16 8 [16 0 0 -16 0 16] {currentfile 16 string readhexstring pop} {currentfile 16 string readhexstring pop} "
                . "{currentfile 16 string readhexstring pop} true 3 colorimage\n" . $planes,
            'cmyk-a85-dict' => $place . "/DeviceCMYK setcolorspace << /ImageType 1 /Width 16 /Height 16 /BitsPerComponent 8 /Decode [0 1 0 1 0 1 0 1] "
                . "/ImageMatrix [16 0 0 -16 0 16] /DataSource currentfile /ASCII85Decode filter >> image\n" . Ascii85::encode($cmyk),
            'indexed' => $place . "[/Indexed /DeviceRGB 3 <FF0000 00A000 0000FF FFD000>] setcolorspace << /ImageType 1 /Width 16 /Height 16 "
                . "/BitsPerComponent 8 /Decode [0 255] /ImageMatrix [16 0 0 -16 0 16] /DataSource <" . bin2hex($index) . "> >> image",
            'separation' => $place . "[/Separation /Orange /DeviceCMYK {dup 0.5 mul exch 0 3 1 roll 0}] setcolorspace << /ImageType 1 /Width 16 /Height 16 "
                . "/BitsPerComponent 8 /Decode [0 1] /ImageMatrix [16 0 0 -16 0 16] /DataSource <" . bin2hex($tint) . "> >> image",
            'imagemask' => "10 10 translate 40 80 scale 0.8 0 0 setrgbcolor 16 16 true [16 0 0 -16 0 16] {<" . bin2hex($bits) . ">} imagemask\n"
                . "1 0 translate 0 0 0.8 setrgbcolor 16 16 false [16 0 0 -16 0 16] {<" . bin2hex($bits) . ">} imagemask",
            'bits-1-and-4' => "10 10 translate 40 80 scale 16 16 1 [16 0 0 -16 0 16] {<" . bin2hex($bits) . ">} image\n"
                . "1 0 translate 16 16 4 [16 0 0 -16 0 16] {<" . bin2hex($gray4) . ">} image",
            'colorkey' => $place . "/DeviceRGB setcolorspace << /ImageType 4 /Width 16 /Height 16 /BitsPerComponent 8 /Decode [0 1 0 1 0 1] "
                . "/MaskColor [255 255 255] /ImageMatrix [16 0 0 -16 0 16] /DataSource <" . bin2hex($keyed) . "> >> image",
            'masked-type3' => $place . "/DeviceRGB setcolorspace << /ImageType 3 /InterleaveType 3 "
                . "/MaskDict << /ImageType 1 /Width 16 /Height 16 /BitsPerComponent 1 /Decode [0 1] /ImageMatrix [16 0 0 -16 0 16] /DataSource <" . bin2hex($circle) . "> >> "
                . "/DataDict << /ImageType 1 /Width 16 /Height 16 /BitsPerComponent 8 /Decode [0 1 0 1 0 1] /ImageMatrix [16 0 0 -16 0 16] /DataSource <" . bin2hex($rgb) . "> >> >> image",
            'rotated' => "50 10 translate 30 rotate 0.9 0.6 scale 16 16 8 [0.16 0 0 -0.16 0 16] {currentfile 48 string readhexstring pop} false 3 colorimage\n" . $hexRows($rgb, 48),
        ];
        if (function_exists('imagecreatetruecolor')) {
            $im = imagecreatetruecolor(32, 32);
            for ($y = 0; $y < 32; $y++) {
                imageline($im, 0, $y, 31, $y, imagecolorallocate($im, $y * 8, 255 - $y * 8, ($y % 8) * 32));
            }
            ob_start();
            imagejpeg($im, null, 90);
            $jpeg = (string) ob_get_clean();
            $body['jpeg'] = $place . "/DeviceRGB setcolorspace << /ImageType 1 /Width 32 /Height 32 /BitsPerComponent 8 /Decode [0 1 0 1 0 1] "
                . "/ImageMatrix [32 0 0 -32 0 32] /DataSource currentfile /ASCII85Decode filter /DCTDecode filter >> image\n" . Ascii85::encode($jpeg);
        }
        $out = [];
        foreach ($body as $name => $code) {
            $out[$name] = "%!PS-Adobe-3.0 EPSF-3.0\n%%Creator: epskit test fixture\n%%BoundingBox: 0 0 100 100\n%%EndComments\n"
                . "0.85 setgray 5 5 90 90 rectfill 0 setgray\ngsave\n$code\ngrestore\nshowpage\n%%EOF\n";
        }

        return $out;
    }

    /**
     * Self-made EPS files with smooth shadings and patterns (100 × 100 pt).
     *
     * @return array<string, string> name => EPS
     */
    public static function gradientSamples(): array
    {
        $circleClip = "newpath 50 50 40 0 360 arc closepath clip\n";
        $rgbFn = '<< /FunctionType 2 /Domain [0 1] /C0 [1 0 0] /C1 [0 0 1] /N 1 >>';
        $meshTri = "[0 10 10 1 0 0  0 90 10 0 1 0  0 50 90 0 0 1  1 90 90 1 1 0]";
        $body = [
            'axial' => $circleClip . "<< /ShadingType 2 /ColorSpace /DeviceRGB /Coords [10 0 90 0] /Function $rgbFn /Extend [true true] >> shfill",
            'radial-stitched' => "<< /ShadingType 3 /ColorSpace /DeviceCMYK /Coords [50 50 0 45 55 40] /Extend [false true] "
                . "/Function << /FunctionType 3 /Domain [0 1] /Bounds [0.5] /Encode [0 1 0 1] /Functions ["
                . "<< /FunctionType 2 /Domain [0 1] /C0 [0 0 0 0] /C1 [1 0 0 0] /N 1 >> << /FunctionType 2 /Domain [0 1] /C0 [1 0 0 0] /C1 [0 1 1 0] /N 2 >>] >> >> shfill",
            'function-sampled' => "10 10 80 80 rectclip << /ShadingType 1 /ColorSpace /DeviceRGB /Domain [0 1 0 1] /Matrix [80 0 0 80 10 10] "
                . "/Function << /FunctionType 0 /Domain [0 1 0 1] /Range [0 1 0 1 0 1] /Size [2 2] /BitsPerSample 8 "
                . "/DataSource <FF0000 00FF00 0000FF FFFF00> >> >> shfill",
            'mesh-free-array' => "<< /ShadingType 4 /ColorSpace /DeviceRGB /DataSource $meshTri >> shfill",
            'mesh-lattice' => "<< /ShadingType 5 /ColorSpace /DeviceRGB /VerticesPerRow 2 /DataSource [10 10 1 0 0  90 10 0 1 0  10 90 0 0 1  90 90 1 1 1] >> shfill",
            'mesh-coons' => "<< /ShadingType 6 /ColorSpace /DeviceRGB /DataSource [0  10 10 10 40 10 70 10 90  40 95 70 85 90 90  90 60 85 30 90 10  "
                . "60 15 30 5  1 0 0  0 1 0  0 0 1  1 1 0] >> shfill",
            'mesh-free-string' => "<< /ShadingType 4 /ColorSpace /DeviceGray /BitsPerCoordinate 8 /BitsPerComponent 8 /BitsPerFlag 8 "
                . "/Decode [0 100 0 100 0 1] /DataSource <000A0A00 005A0AFF 00325AFF 015A5A40> >> shfill",
            'pattern-shading' => "<< /PatternType 2 /Shading << /ShadingType 2 /ColorSpace /DeviceRGB /Coords [0 0 0 80] /Function $rgbFn >> >> "
                . "matrix makepattern setpattern 10 10 moveto 90 10 lineto 50 90 lineto closepath fill",
            'tiling-colored' => "<< /PatternType 1 /PaintType 1 /TilingType 1 /BBox [0 0 20 20] /XStep 20 /YStep 20 "
                . "/PaintProc { pop 1 0 0 setrgbcolor 0 0 10 10 rectfill 0 0 1 setrgbcolor 10 10 10 10 rectfill } >> "
                . "[1 0 0 1 5 5] makepattern setpattern 10 10 80 80 rectfill",
            'tiling-uncolored' => "<< /PatternType 1 /PaintType 2 /TilingType 1 /BBox [0 0 16 16] /XStep 16 /YStep 16 "
                . "/PaintProc { pop 8 8 5 0 360 arc fill } >> matrix makepattern /P exch def "
                . "/DeviceRGB setcolorspace 0 0.6 0 P setpattern 10 10 80 40 rectfill 0.8 0 0.8 P setpattern 10 50 80 40 rectfill",
            'separation-axial' => "<< /ShadingType 2 /ColorSpace [/Separation /Teal /DeviceCMYK {dup 0 3 1 roll 0.4 mul 0}] /Coords [10 10 90 90] "
                . "/Function << /FunctionType 2 /Domain [0 1] /C0 [0] /C1 [1] /N 1 >> /Extend [true true] >> shfill",
        ];
        $out = [];
        foreach ($body as $name => $code) {
            $out[$name] = "%!PS-Adobe-3.0 EPSF-3.0\n%%Creator: epskit test fixture\n%%BoundingBox: 0 0 100 100\n%%EndComments\n"
                . "0.9 setgray 0 0 100 100 rectfill 0 setgray\ngsave\n$code\ngrestore\nshowpage\n%%EOF\n";
        }

        return $out;
    }

    /** The decompressed stream of PDF object $id (or of the page's /Contents when $id is null). */
    public static function pdfStream(string $pdf, ?int $id = null): string
    {
        if ($id === null) {
            preg_match('/\/Contents (\d+) 0 R/', $pdf, $m);
            $id = (int) ($m[1] ?? 0);
        }
        if (preg_match('/(?:^|\n)' . $id . ' 0 obj\n<< (.*?)>>\nstream\n(.*?)\nendstream/s', $pdf, $m) !== 1) {
            return '';
        }

        return str_contains($m[1], 'FlateDecode') ? (string) gzuncompress($m[2]) : $m[2];
    }

    /** The dictionary text of PDF object $id. */
    public static function pdfObject(string $pdf, int $id): string
    {
        return preg_match('/(?:^|\n)' . $id . ' 0 obj\n(.*?)\nendobj/s', $pdf, $m) === 1 ? $m[1] : '';
    }

    /** eexec encryption (Adobe Type 1 Font Format), with four leading random bytes, as binary or hex. */
    public static function eexecEncrypt(string $plain, bool $hex): string
    {
        $r = 55665;
        $out = '';
        foreach (str_split("abcd" . $plain) as $ch) {
            $c = ord($ch) ^ ($r >> 8);
            $r = (($c + $r) * 52845 + 22719) & 0xFFFF;
            $out .= chr($c);
        }

        return $hex ? implode("\n", str_split(strtoupper(bin2hex($out)), 64)) : $out;
    }

    private static function applyPredictor(string $data, int $rowBytes, int $spp): string
    {
        $out = $data;
        $rows = intdiv(strlen($data), $rowBytes);
        for ($y = 0; $y < $rows; $y++) {
            for ($x = $rowBytes - 1; $x >= $spp; $x--) {
                $p = $y * $rowBytes + $x;
                $out[$p] = chr((ord($data[$p]) - ord($data[$p - $spp])) & 0xFF);
            }
        }

        return $out;
    }
}
