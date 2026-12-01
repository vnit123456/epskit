<?php

declare(strict_types=1);

namespace Epskit\Render;

use Epskit\EpskitException;
use Epskit\PostScript\Limits;

/** Image size helpers shared by the renderers. */
final class ImageSize
{
    /**
     * The size an image of $w × $h pixels gets when it must fit in $maxWidth × $maxHeight: scaled down with
     * the aspect ratio kept, never enlarged, at least 1 × 1.
     *
     * @return array{int, int}
     */
    public static function fit(int $w, int $h, ?int $maxWidth, ?int $maxHeight): array
    {
        $scale = 1.0;
        if ($maxWidth !== null && $maxWidth > 0 && $w > $maxWidth) {
            $scale = min($scale, $maxWidth / $w);
        }
        if ($maxHeight !== null && $maxHeight > 0 && $h > $maxHeight) {
            $scale = min($scale, $maxHeight / $h);
        }
        if ($scale >= 1.0) {
            return [$w, $h];
        }
        $fw = max(1, (int) round($w * $scale));
        $fh = max(1, (int) round($h * $scale));

        return [$maxWidth !== null && $maxWidth > 0 ? min($fw, $maxWidth) : $fw, $maxHeight !== null && $maxHeight > 0 ? min($fh, $maxHeight) : $fh];
    }

    /**
     * Throws when $bytes more would exceed memory_limit: PHP would otherwise stop the script with a fatal
     * error that cannot be caught.
     */
    public static function ensureMemory(int $bytes, int $w, int $h): void
    {
        Limits::ensureMemory($bytes, sprintf('an image of %d × %d pixels (use a lower dpi or maxWidth / maxHeight)', $w, $h));
    }

    /**
     * Writes the resolution an image file declares (JPEG: JFIF density; PNG: pHYs chunk), which programs that
     * place images by physical size use (word processors, layout applications). The pixels do not change.
     */
    public static function tagResolution(string $image, int $dpi): string
    {
        $dpi = max(1, min(65535, $dpi));
        if (str_starts_with($image, "\xFF\xD8")) {
            $p = strpos(substr($image, 0, 64), "JFIF\0");
            if ($p !== false && $p >= 6 && substr($image, $p - 4, 2) === "\xFF\xE0") {
                return substr($image, 0, $p + 7) . "\x01" . pack('nn', $dpi, $dpi) . substr($image, $p + 12);
            }
            $app0 = "\xFF\xE0" . pack('n', 16) . "JFIF\0\x01\x01\x01" . pack('nn', $dpi, $dpi) . "\0\0";

            return "\xFF\xD8" . $app0 . substr($image, 2);
        }
        if (str_starts_with($image, "\x89PNG\r\n\x1a\n")) {
            $ppm = (int) round($dpi / 0.0254);
            $data = pack('NN', $ppm, $ppm) . "\x01";
            $chunk = pack('N', 9) . 'pHYs' . $data . pack('N', crc32('pHYs' . $data));
            // replace an existing pHYs chunk, else insert one after IHDR (which is 8 + 25 bytes from the start)
            $pos = 8;
            while ($pos + 8 <= strlen($image)) {
                $len = unpack('N', $image, $pos)[1];
                $type = substr($image, $pos + 4, 4);
                if ($type === 'pHYs') {
                    return substr($image, 0, $pos) . $chunk . substr($image, $pos + 12 + $len);
                }
                if ($type === 'IDAT' || $type === 'IEND') {
                    break;
                }
                $pos += 12 + $len;
            }

            return substr($image, 0, 33) . $chunk . substr($image, 33);
        }

        return $image;
    }

    /**
     * Writes an XMP packet into a JPEG (an APP1 segment after JFIF, as Adobe applications do) or a PNG (an
     * iTXt chunk "XML:com.adobe.xmp" before the image data), replacing one that is already there.
     */
    public static function embedXmp(string $image, string $packet): string
    {
        if (str_starts_with($image, "\xFF\xD8")) {
            $name = "http://ns.adobe.com/xap/1.0/\0";
            if (strlen($name) + strlen($packet) + 2 > 0xFFFF) {
                throw new EpskitException('metadata too large for a JPEG segment');
            }
            $segment = "\xFF\xE1" . pack('n', strlen($name) + strlen($packet) + 2) . $name . $packet;
            // walk the markers before the image data: keep APP0 first, drop an older XMP segment
            $pos = 2;
            $insert = 2;
            while ($pos + 4 <= strlen($image) && $image[$pos] === "\xFF") {
                $marker = ord($image[$pos + 1]);
                if ($marker === 0xDA || $marker < 0xC0) {
                    break;
                }
                $len = unpack('n', $image, $pos + 2)[1];
                $isXmp = $marker === 0xE1 && substr($image, $pos + 4, strlen($name)) === $name;
                if ($marker === 0xE0) {
                    $insert = $pos + 2 + $len;
                }
                if ($isXmp) {
                    $image = substr($image, 0, $pos) . substr($image, $pos + 2 + $len);
                    continue;
                }
                $pos += 2 + $len;
            }

            return substr($image, 0, $insert) . $segment . substr($image, $insert);
        }
        if (str_starts_with($image, "\x89PNG\r\n\x1a\n")) {
            $data = "XML:com.adobe.xmp\0\0\0\0\0" . $packet;
            $chunk = pack('N', strlen($data)) . 'iTXt' . $data . pack('N', crc32('iTXt' . $data));
            $pos = 8;
            while ($pos + 8 <= strlen($image)) {
                $len = unpack('N', $image, $pos)[1];
                $type = substr($image, $pos + 4, 4);
                if ($type === 'iTXt' && str_starts_with(substr($image, $pos + 8, 18), "XML:com.adobe.xmp\0")) {
                    $image = substr($image, 0, $pos) . substr($image, $pos + 12 + $len);
                    continue;
                }
                if ($type === 'IDAT' || $type === 'IEND') {
                    return substr($image, 0, $pos) . $chunk . substr($image, $pos);
                }
                $pos += 12 + $len;
            }
        }

        return $image;
    }

    /** Images larger than this (width × height) are not sharpened: their lines are several pixels wide anyway. */
    public const SHARPEN_MAX_PIXELS = 16_000_000;

    /**
     * Sharpens a rendered image slightly, as image programs do when they make an image smaller ("bicubic
     * sharper"): anti-aliasing spreads a line about one pixel wide over two lighter pixels, which makes thin
     * lines look faint in small thumbnails; this brings back their contrast and the detail of photos.
     * $amount 0 does nothing; 0.2 is light, 0.35 starts to show halos. Skipped for very large images and when
     * the memory for GD's working copy is not there.
     */
    public static function sharpen(\GdImage $im, float $amount): void
    {
        $k = max(0.0, min(1.0, $amount));
        $pixels = imagesx($im) * imagesy($im);
        if ($k <= 0.0 || $pixels > self::SHARPEN_MAX_PIXELS) {
            return;
        }
        $left = Limits::memoryLeft();
        if ($left !== null && 5 * $pixels > $left) {
            return;
        }
        imageconvolution($im, [[0.0, -$k, 0.0], [-$k, 1.0 + 4.0 * $k, -$k], [0.0, -$k, 0.0]], 1.0, 0.0);
    }

    /**
     * Scales a PNG / JPEG down to fit (GD, resampled) and sharpens it ($sharpen > 0); returns it unchanged
     * when it already fits and is not to be sharpened.
     */
    public static function shrink(string $image, string $format, int $quality, ?int $maxWidth, ?int $maxHeight, float $sharpen = 0.0): string
    {
        $size = @getimagesizefromstring($image);
        if ($size === false) {
            throw new EpskitException('unreadable image');
        }
        [$w, $h] = ImageSize::fit($size[0], $size[1], $maxWidth, $maxHeight);
        $sharpen = $w * $h <= self::SHARPEN_MAX_PIXELS ? $sharpen : 0.0;
        $sameFormat = ($size[2] === IMAGETYPE_JPEG) === ($format === PdfRenderer::JPEG);
        if ($w === $size[0] && $h === $size[1] && $sharpen <= 0.0 && $sameFormat) {
            return $image;
        }
        if (!extension_loaded('gd')) {
            throw new EpskitException('ext-gd is needed to fit the image in the requested size');
        }
        self::ensureMemory(4 * ($size[0] * $size[1] + 2 * $w * $h) + 2 * strlen($image), $size[0], $size[1]);
        $src = @imagecreatefromstring($image);
        if ($src === false) {
            throw new EpskitException('GD cannot read the image');
        }
        if ($w !== $size[0] || $h !== $size[1]) {
            $dst = imagecreatetruecolor($w, $h);
            imagefill($dst, 0, 0, 0xFFFFFF);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $size[0], $size[1]);
            $src = $dst;
        }
        self::sharpen($src, $sharpen);
        ob_start();
        $format === PdfRenderer::JPEG ? imagejpeg($src, null, max(1, min(100, $quality))) : imagepng($src, null, 6);

        return (string) ob_get_clean();
    }
}
