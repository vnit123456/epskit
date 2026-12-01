<?php

declare(strict_types=1);

namespace Epskit\Image;

/**
 * Reads the size of a JPEG stream from its SOF marker, without decoding it.
 */
final class JpegInfo
{
    /**
     * @return array{width: int, height: int, components: int}|null null when the data is not a JPEG stream
     */
    public static function read(string $jpeg): ?array
    {
        $len = strlen($jpeg);
        if ($len < 4 || $jpeg[0] !== "\xFF" || $jpeg[1] !== "\xD8") {
            return null;
        }
        $o = 2;
        while ($o + 9 < $len) {
            if ($jpeg[$o] !== "\xFF") {
                $o++;
                continue;
            }
            $m = ord($jpeg[$o + 1]);
            if ($m === 0xFF) {
                $o++;
                continue;
            }
            if ($m === 0x01 || ($m >= 0xD0 && $m <= 0xD8)) {
                $o += 2;
                continue;
            }
            $segLen = unpack('n', $jpeg, $o + 2)[1];
            if ($m >= 0xC0 && $m <= 0xCF && $m !== 0xC4 && $m !== 0xC8 && $m !== 0xCC) {
                $v = unpack('Cprecision/nheight/nwidth/Ccomponents', $jpeg, $o + 4);

                return ['width' => $v['width'], 'height' => $v['height'], 'components' => $v['components']];
            }
            $o += 2 + $segLen;
        }

        return null;
    }

    /**
     * The color transform of the Adobe APP14 marker (0 = none / CMYK, 1 = YCbCr, 2 = YCCK), or null when absent.
     */
    public static function adobeTransform(string $jpeg): ?int
    {
        $m = self::findAdobeMarker($jpeg);

        return $m === null ? null : ord($jpeg[$m[0] + 15]);
    }

    /**
     * Removes the Adobe APP14 marker of a 4-channel JPEG whose transform is 0.
     *
     * Decoders such as libjpeg/GD treat CMYK JPEGs carrying this marker as "inverted" (the convention of
     * standalone Photoshop JPEG files). JPEG data inside PostScript is not inverted (Photoshop EPS uses
     * Decode [0 1 0 1 0 1 0 1]), so without the marker the same decoders show the right colors.
     */
    public static function withoutAdobeInversion(string $jpeg): string
    {
        $info = self::read($jpeg);
        $m = self::findAdobeMarker($jpeg);
        if ($info === null || $info['components'] !== 4 || $m === null || ord($jpeg[$m[0] + 15]) !== 0) {
            return $jpeg;
        }

        return substr($jpeg, 0, $m[0]) . substr($jpeg, $m[0] + $m[1]);
    }

    /** @return array{int, int}|null offset and total length (marker + segment) of the Adobe APP14 segment */
    private static function findAdobeMarker(string $jpeg): ?array
    {
        $len = strlen($jpeg);
        if ($len < 4 || $jpeg[0] !== "\xFF" || $jpeg[1] !== "\xD8") {
            return null;
        }
        $o = 2;
        while ($o + 4 <= $len && $jpeg[$o] === "\xFF") {
            $marker = ord($jpeg[$o + 1]);
            if ($marker === 0xDA || $marker === 0xD9) {
                break; // start of scan: no more header markers
            }
            $segLen = unpack('n', $jpeg, $o + 2)[1];
            if ($marker === 0xEE && $segLen >= 12 && substr($jpeg, $o + 4, 5) === 'Adobe' && $o + 16 <= $len) {
                return [$o, 2 + $segLen];
            }
            $o += 2 + $segLen;
        }

        return null;
    }
}
