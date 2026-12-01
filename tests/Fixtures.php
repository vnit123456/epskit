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
