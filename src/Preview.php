<?php

declare(strict_types=1);

namespace Epskit;

use Epskit\Image\PngWriter;
use Epskit\Image\Raster;
use Epskit\Image\TiffReader;

/**
 * One preview image found in an EPS file. Decoding is lazy: listing previews is cheap, and the pixels are
 * only decoded by raster() / toPng().
 *
 * format is the native encoding of data(): "jpeg", "tiff", "wmf", or "raw" (no native file; use raster()).
 */
final class Preview
{
    private ?string $data = null;

    /**
     * @param \Closure(): string $dataLoader returns the native bytes (not used for "raw")
     * @param (\Closure(int): Raster)|null $rasterLoader decodes to a raster, given a pixel limit
     */
    public function __construct(
        public readonly PreviewSource $source,
        public readonly int $width,
        public readonly int $height,
        public readonly string $format,
        public readonly ?string $colorModel,
        private readonly \Closure $dataLoader,
        private readonly ?\Closure $rasterLoader = null,
        private readonly bool $bgr = false,
    ) {
    }

    public function longSide(): int
    {
        return max($this->width, $this->height);
    }

    public function mimeType(): ?string
    {
        return match ($this->format) {
            'jpeg' => 'image/jpeg',
            'tiff' => 'image/tiff',
            'wmf' => 'image/wmf',
            default => null,
        };
    }

    /**
     * The preview in its native encoding (JPEG, TIFF or WMF bytes).
     *
     * @throws EpskitException for "raw" previews, which have no native file
     */
    public function data(): string
    {
        if ($this->format === 'raw') {
            throw new EpskitException('This preview has no native file format; use raster() or toPng()');
        }

        return $this->data ??= ($this->dataLoader)();
    }

    /**
     * Decoded pixels. JPEG previews need the GD extension.
     *
     * @throws EpskitException when the preview cannot be decoded
     */
    public function raster(int $maxPixels = 50_000_000): Raster
    {
        if ($this->rasterLoader !== null) {
            return ($this->rasterLoader)($maxPixels);
        }

        return match ($this->format) {
            'tiff' => TiffReader::read($this->data(), $maxPixels),
            'jpeg' => self::gdToRaster(self::gdImage($this->data()), $this->bgr),
            default => throw new EpskitException('Cannot decode a ' . $this->format . ' preview'),
        };
    }

    /**
     * The preview as a PNG file. JPEG previews are converted with GD (fast path); other formats are
     * decoded and encoded by epskit itself.
     *
     * @param int|null $dpi optional resolution stored in the PNG
     * @throws EpskitException when the preview cannot be converted
     */
    public function toPng(int $maxPixels = 50_000_000, ?int $dpi = null): string
    {
        if ($this->format === 'jpeg' && !$this->bgr) {
            $image = self::gdImage($this->data());
            if ($dpi !== null) {
                imageresolution($image, $dpi, $dpi);
            }
            ob_start();
            imagepng($image);

            return (string) ob_get_clean();
        }

        return PngWriter::write($this->raster($maxPixels), 6, $dpi);
    }

    private static function gdImage(string $jpeg): \GdImage
    {
        if (!function_exists('imagecreatefromstring')) {
            throw new EpskitException('The GD extension is required to decode JPEG previews');
        }
        $image = @imagecreatefromstring($jpeg);
        if ($image === false) {
            throw new EpskitException('GD could not decode the JPEG preview');
        }

        return $image;
    }

    private static function gdToRaster(\GdImage $image, bool $bgr): Raster
    {
        $w = imagesx($image);
        $h = imagesy($image);
        $parts = [];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($image, $x, $y);
                $r = ($c >> 16) & 0xFF;
                $g = ($c >> 8) & 0xFF;
                $b = $c & 0xFF;
                $parts[] = $bgr ? chr($b) . chr($g) . chr($r) : chr($r) . chr($g) . chr($b);
            }
        }

        return new Raster($w, $h, Raster::RGB, implode('', $parts));
    }
}
