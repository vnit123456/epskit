<?php

declare(strict_types=1);

namespace Epskit;

use Epskit\Image\JpegInfo;

/**
 * Thumbnails stored in the document XMP packet (xmp:Thumbnails / xmpGImg:*), as written by Illustrator,
 * InDesign and other Adobe applications. Only the first XMP packet of the file is used: later packets
 * usually belong to placed images, not to the document itself.
 */
final class Xmp
{
    /**
     * @return list<array{width: int, height: int, format: string, data: string}> thumbnails in file order
     */
    public static function thumbnails(string $postScript): array
    {
        $start = strpos($postScript, '<x:xmpmeta');
        if ($start === false) {
            return [];
        }
        $end = strpos($postScript, '</x:xmpmeta>', $start);
        if ($end === false) {
            return [];
        }
        $packet = substr($postScript, $start, $end - $start);

        $out = [];
        // Element form: <rdf:li ...> <xmpGImg:width>256</xmpGImg:width> ... <xmpGImg:image>base64</xmpGImg:image> </rdf:li>
        // Attribute form: <rdf:li xmpGImg:width="256" ... xmpGImg:image="base64"/>
        preg_match_all('/<rdf:li\b[^>]*?(?:\/>|>.*?<\/rdf:li>)/s', $packet, $items);
        foreach ($items[0] as $item) {
            if (!str_contains($item, 'xmpGImg:image')) {
                continue;
            }
            $field = static function (string $name) use ($item): ?string {
                if (preg_match('/xmpGImg:' . $name . '\s*(?:>([^<]*)<|=\s*"([^"]*)")/', $item, $m) !== 1) {
                    return null;
                }

                return ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
            };
            $base64 = preg_replace('/&#x[0-9A-Fa-f]+;|&#\d+;|\s+/', '', (string) $field('image')) ?? '';
            $data = base64_decode($base64, true);
            if ($data === false || $data === '') {
                continue;
            }
            $format = strtolower((string) ($field('format') ?? 'jpeg'));
            $width = (int) $field('width');
            $height = (int) $field('height');
            $info = JpegInfo::read($data);
            if ($info !== null) {
                $format = 'jpeg';
                $width = $info['width'];
                $height = $info['height'];
            }
            $out[] = ['width' => $width, 'height' => $height, 'format' => $format, 'data' => $data];
        }

        return $out;
    }
}
