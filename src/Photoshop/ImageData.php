<?php

declare(strict_types=1);

namespace Epskit\Photoshop;

use Epskit\Codec\Ascii85;
use Epskit\Codec\AsciiHex;
use Epskit\EpskitException;
use Epskit\Image\Raster;

/**
 * The single raster image of a Photoshop EPS file, announced by the comment
 *
 *   %ImageData: <columns> <rows> <depth> <mode> <pad channels> <block size> <encoding> "<data start>"
 *
 * mode: 1 = grayscale / bitmap / duotone (1 channel), 2 = Lab, 3 = RGB, 4 = CMYK.
 * Uncompressed data is line-interleaved: for each row, every channel (plus the pad channels) is stored
 * as a block of <block size> bytes. JPEG data is one DCT stream. The transport encoding (binary, hex,
 * ASCII85) is read from the image header code that precedes the data.
 */
final class ImageData
{
    private const MODES = [1 => Raster::GRAY, 2 => Raster::LAB, 3 => Raster::RGB, 4 => Raster::CMYK];

    /** @var array{string, int}|null image header code and data offset, once found */
    private ?array $located = null;

    private function __construct(
        public readonly int $columns,
        public readonly int $rows,
        public readonly int $depth,
        public readonly int $mode,
        public readonly int $padChannels,
        public readonly int $blockSize,
        public readonly int $encoding,
        public readonly string $dataStart,
        private readonly string $postScript,
        private readonly int $commentOffset,
    ) {
    }

    /** Returns null when there is no (well-formed) %ImageData comment. */
    public static function fromPostScript(string $postScript): ?self
    {
        if (preg_match('/%ImageData:[ \t]*(\d+)[ \t]+(\d+)[ \t]+(\d+)[ \t]+(\d+)[ \t]+(\d+)[ \t]+(\d+)[ \t]+(\d+)[ \t]+"([^"\r\n]+)"/', $postScript, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $v = array_map(static fn (array $g): string => $g[0], $m);

        return new self((int) $v[1], (int) $v[2], (int) $v[3], (int) $v[4], (int) $v[5], (int) $v[6], (int) $v[7], $v[8], $postScript, $m[0][1]);
    }

    public function colorModel(): string
    {
        return self::MODES[$this->mode] ?? throw new EpskitException('Photoshop EPS: unknown image mode ' . $this->mode);
    }

    /** True when the image data is a JPEG (DCT) stream. */
    public function isJpeg(): bool
    {
        [$header] = $this->locate();

        return str_contains($header, '/DCTDecode');
    }

    /**
     * The JPEG stream of a JPEG-encoded image.
     *
     * @throws EpskitException when the image is not JPEG-encoded or the data is damaged
     */
    public function jpeg(): string
    {
        [$header, $start] = $this->locate();
        if (!str_contains($header, '/DCTDecode')) {
            throw new EpskitException('Photoshop EPS: image data is not JPEG');
        }
        if (str_contains($header, '/ASCII85Decode')) {
            $jpeg = Ascii85::decode($this->postScript, $start);
        } else {
            $jpeg = substr($this->postScript, $start, $this->binaryLength($start));
        }
        if (!str_starts_with($jpeg, "\xFF\xD8")) {
            throw new EpskitException('Photoshop EPS: JPEG data does not start with an SOI marker');
        }

        return $jpeg;
    }

    /**
     * Decodes uncompressed image data into a raster (8 bits per channel).
     *
     * @param string|null $duotonePalette 256 RGB entries to map grayscale duotone data, if known
     * @throws EpskitException on JPEG data, unsupported layout or damaged data
     */
    public function raster(int $maxPixels = 50_000_000, ?string $duotonePalette = null): Raster
    {
        if ($this->columns <= 0 || $this->rows <= 0) {
            throw new EpskitException('Photoshop EPS: invalid image size');
        }
        if ($this->columns * $this->rows > $maxPixels) {
            throw new EpskitException(sprintf('Photoshop EPS: %dx%d exceeds the pixel limit', $this->columns, $this->rows));
        }
        [$header, $start] = $this->locate();
        if (str_contains($header, '/DCTDecode')) {
            throw new EpskitException('Photoshop EPS: image data is JPEG, use jpeg()');
        }
        $model = $this->colorModel();
        $channels = Raster::channelsOf($model);
        if (!in_array($this->depth, [1, 8], true) || ($this->depth === 1 && $channels !== 1)) {
            throw new EpskitException('Photoshop EPS: unsupported bit depth ' . $this->depth);
        }
        $rowBytes = intdiv($this->columns * $this->depth + 7, 8);
        if ($this->blockSize < $rowBytes) {
            throw new EpskitException('Photoshop EPS: block size smaller than a row');
        }
        $perRow = ($channels + $this->padChannels) * $this->blockSize;
        $total = $perRow * $this->rows;
        if (str_contains($header, '/ASCII85Decode')) {
            $raw = Ascii85::decode($this->postScript, $start);
        } elseif (str_contains($header, 'readhexstring')) {
            $raw = AsciiHex::decodeCount($this->postScript, $start, $total);
        } else {
            $raw = substr($this->postScript, $start, $total);
        }
        if (strlen($raw) < $total) {
            throw new EpskitException(sprintf('Photoshop EPS: image data is truncated (%d of %d bytes)', strlen($raw), $total));
        }

        $rows = [];
        for ($y = 0; $y < $this->rows; $y++) {
            $base = $y * $perRow;
            if ($channels === 1) {
                $rows[] = substr($raw, $base, $rowBytes);
                continue;
            }
            $planes = [];
            for ($c = 0; $c < $channels; $c++) {
                $planes[] = str_split(substr($raw, $base + $c * $this->blockSize, $rowBytes));
            }
            $rows[] = implode('', array_map(static fn (string ...$px): string => implode('', $px), ...$planes));
        }
        $pixels = implode('', $rows);

        if ($this->depth === 1) {
            // Decode [0 1] on DeviceGray: bit 1 is white.
            $map = [];
            for ($b = 0; $b < 256; $b++) {
                $s = '';
                for ($k = 7; $k >= 0; $k--) {
                    $s .= ($b >> $k) & 1 ? "\xFF" : "\x00";
                }
                $map[chr($b)] = $s;
            }
            $expanded = [];
            for ($y = 0; $y < $this->rows; $y++) {
                $expanded[] = substr(strtr(substr($pixels, $y * $rowBytes, $rowBytes), $map), 0, $this->columns);
            }
            $pixels = implode('', $expanded);
        }

        if ($model === Raster::GRAY && $duotonePalette !== null && strlen($duotonePalette) === 768) {
            $lut = [];
            for ($i = 0; $i < 256; $i++) {
                $lut[chr($i)] = substr($duotonePalette, $i * 3, 3);
            }

            return new Raster($this->columns, $this->rows, Raster::RGB, strtr($pixels, $lut));
        }

        return new Raster($this->columns, $this->rows, $model, $pixels);
    }

    /**
     * For duotone / tritone images: the 256-entry RGB-like lookup of PhotoshopDuotoneAltColorSpace,
     * which describes how the inks look. Returns null when absent.
     */
    public function duotonePalette(): ?string
    {
        [$header] = $this->locate();
        if (preg_match('/\/PhotoshopDuotoneAltColorSpace\s*\[\s*\/Indexed\s*\[.*?\]\s*255\s*<([0-9A-Fa-f\s]+)>/s', $header, $m) !== 1) {
            return null;
        }
        $hex = preg_replace('/\s+/', '', $m[1]) ?? '';

        return strlen($hex) === 1536 ? (string) hex2bin($hex) : null;
    }

    /**
     * Finds the image header code and the offset where the data begins: just after the line that holds
     * only the data start token (for example "beginimage") and its end-of-line.
     *
     * @return array{string, int}
     */
    private function locate(): array
    {
        if ($this->located !== null) {
            return $this->located;
        }
        $from = $this->commentOffset;
        $binary = strpos($this->postScript, '%%BeginBinary', $from);
        $searchFrom = $binary !== false ? $binary : $from;
        $pattern = '/[\r\n]' . preg_quote($this->dataStart, '/') . '(\r\n|\r|\n|[ \t])/';
        if (preg_match($pattern, $this->postScript, $m, PREG_OFFSET_CAPTURE, $searchFrom) !== 1) {
            throw new EpskitException('Photoshop EPS: data start "' . $this->dataStart . '" not found');
        }
        $header = substr($this->postScript, $from, $m[0][1] - $from);
        $start = $m[0][1] + strlen($m[0][0]);

        return $this->located = [$header, $start];
    }

    /** Length of binary data from %%BeginBinary (which counts from the data start line), else up to %%EndBinary. */
    private function binaryLength(int $start): int
    {
        if (preg_match('/%%BeginBinary:\s*(\d+)/', $this->postScript, $m, PREG_OFFSET_CAPTURE, $this->commentOffset) === 1) {
            $dataLine = strrpos(substr($this->postScript, 0, $start - 1), $this->dataStart);
            if ($dataLine !== false) {
                return max(0, (int) $m[1][0] - ($start - $dataLine));
            }
        }
        $end = strpos($this->postScript, '%%EndBinary', $start);

        return ($end === false ? strlen($this->postScript) : $end) - $start;
    }
}
