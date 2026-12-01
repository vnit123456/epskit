<?php

declare(strict_types=1);

namespace Epskit;

/**
 * The 30-byte binary header of a "DOS EPS" file (EPSF 3.0 specification, section on
 * Windows metafile / TIFF previews). All integers are little-endian.
 *
 *   0  magic C5 D0 D3 C6
 *   4  PostScript section offset     8  PostScript section length
 *  12  WMF preview offset           16  WMF preview length
 *  20  TIFF preview offset          24  TIFF preview length
 *  28  checksum (0xFFFF = ignore)
 */
final class DosHeader
{
    public const MAGIC = "\xC5\xD0\xD3\xC6";
    public const SIZE = 30;

    public function __construct(
        public readonly int $psOffset,
        public readonly int $psLength,
        public readonly int $wmfOffset,
        public readonly int $wmfLength,
        public readonly int $tiffOffset,
        public readonly int $tiffLength,
        public readonly int $checksum,
    ) {
    }

    /**
     * Returns null when the data does not start with the DOS EPS magic number.
     *
     * @throws EpskitException when the magic is present but the header is truncated
     */
    public static function parse(string $data): ?self
    {
        if (strncmp($data, self::MAGIC, 4) !== 0) {
            return null;
        }
        if (strlen($data) < self::SIZE) {
            throw new EpskitException('DOS EPS header is truncated');
        }
        $v = unpack('VpsOff/VpsLen/VwmfOff/VwmfLen/VtifOff/VtifLen/vsum', $data, 4);

        return new self($v['psOff'], $v['psLen'], $v['wmfOff'], $v['wmfLen'], $v['tifOff'], $v['tifLen'], $v['sum']);
    }

    /**
     * Returns the [offset, length] of a section clamped to the file, or null when the section is absent or invalid.
     *
     * @return array{int, int}|null
     */
    public static function section(int $offset, int $length, int $fileSize): ?array
    {
        if ($length <= 0 || $offset < self::SIZE || $offset >= $fileSize) {
            return null;
        }

        return [$offset, min($length, $fileSize - $offset)];
    }
}
