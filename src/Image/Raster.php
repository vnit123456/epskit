<?php

declare(strict_types=1);

namespace Epskit\Image;

use Epskit\EpskitException;

/**
 * An uncompressed image with 8 bits per channel, pixel-interleaved, rows top to bottom.
 */
final class Raster
{
    public const GRAY = 'gray';
    public const GRAY_ALPHA = 'gray+alpha';
    public const RGB = 'rgb';
    public const RGBA = 'rgba';
    public const CMYK = 'cmyk';
    /** CIE L*a*b* stored as L = 0..255 (0..100), a and b offset by 128. */
    public const LAB = 'lab';

    private const CHANNELS = [
        self::GRAY => 1, self::GRAY_ALPHA => 2, self::RGB => 3, self::RGBA => 4, self::CMYK => 4, self::LAB => 3,
    ];

    public function __construct(
        public readonly int $width,
        public readonly int $height,
        public readonly string $colorModel,
        public readonly string $pixels,
    ) {
        if (!isset(self::CHANNELS[$colorModel])) {
            throw new EpskitException('Unknown color model: ' . $colorModel);
        }
        if ($width <= 0 || $height <= 0) {
            throw new EpskitException('Raster size must be positive');
        }
        $expected = $width * $height * self::CHANNELS[$colorModel];
        if (strlen($pixels) !== $expected) {
            throw new EpskitException(sprintf('Raster data has %d bytes, expected %d', strlen($pixels), $expected));
        }
    }

    public static function channelsOf(string $colorModel): int
    {
        return self::CHANNELS[$colorModel] ?? throw new EpskitException('Unknown color model: ' . $colorModel);
    }

    public function channels(): int
    {
        return self::CHANNELS[$this->colorModel];
    }

    /** Returns a raster that PNG can store directly: CMYK and Lab are converted to RGB. */
    public function toDisplay(): self
    {
        return match ($this->colorModel) {
            self::CMYK => new self($this->width, $this->height, self::RGB, ColorConvert::cmykToRgb($this->pixels)),
            self::LAB => new self($this->width, $this->height, self::RGB, ColorConvert::labToRgb($this->pixels)),
            default => $this,
        };
    }

    /** Returns the channel values of one pixel. @return list<int> */
    public function pixel(int $x, int $y): array
    {
        $n = $this->channels();

        return array_values(unpack('C' . $n, $this->pixels, ($y * $this->width + $x) * $n));
    }
}
