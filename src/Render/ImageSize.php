<?php

declare(strict_types=1);

namespace Epskit\Render;

use Epskit\EpskitException;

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

    /** Scales a PNG / JPEG down to fit (GD, resampled); returns it unchanged when it already fits. */
    public static function shrink(string $image, string $format, int $quality, ?int $maxWidth, ?int $maxHeight): string
    {
        if ($maxWidth === null && $maxHeight === null) {
            return $image;
        }
        $size = @getimagesizefromstring($image);
        if ($size === false) {
            throw new EpskitException('unreadable image');
        }
        [$w, $h] = ImageSize::fit($size[0], $size[1], $maxWidth, $maxHeight);
        if ($w === $size[0] && $h === $size[1]) {
            return $image;
        }
        if (!extension_loaded('gd')) {
            throw new EpskitException('ext-gd is needed to fit the image in the requested size');
        }
        $src = @imagecreatefromstring($image);
        if ($src === false) {
            throw new EpskitException('GD cannot read the image');
        }
        $dst = imagecreatetruecolor($w, $h);
        imagefill($dst, 0, 0, 0xFFFFFF);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $size[0], $size[1]);
        ob_start();
        $format === PdfRenderer::JPEG ? imagejpeg($dst, null, max(1, min(100, $quality))) : imagepng($dst, null, 6);

        return (string) ob_get_clean();
    }
}
