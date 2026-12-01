<?php

declare(strict_types=1);

namespace Epskit\Photoshop;

use Epskit\EpskitException;

/**
 * Photoshop image resources embedded in an EPS file between "%BeginPhotoshop: <length>" and
 * "%EndPhotoshop" as hexadecimal comment lines. Each resource is: "8BIM", id (u16), Pascal name padded
 * to an even length, data size (u32), data padded to an even length (all big-endian).
 */
final class ImageResources
{
    public const THUMBNAIL = 1036;      // JPEG, RGB order (Photoshop 5 and later)
    public const THUMBNAIL_OLD = 1033;  // JPEG, BGR order (Photoshop 4)

    /** @param array<int, string> $resources */
    private function __construct(private readonly array $resources)
    {
    }

    /** Returns null when the PostScript has no %BeginPhotoshop block. */
    public static function fromPostScript(string $postScript): ?self
    {
        $start = strpos($postScript, '%BeginPhotoshop:');
        if ($start === false) {
            return null;
        }
        $end = strpos($postScript, '%EndPhotoshop', $start);
        $block = substr($postScript, $start, $end === false ? null : $end - $start);
        $firstBreak = strcspn($block, "\r\n");
        $hex = preg_replace('/[^0-9A-Fa-f]+/', '', preg_replace('/^%/m', '', str_replace("\r", "\n", substr($block, $firstBreak))) ?? '') ?? '';
        if (strlen($hex) % 2 === 1) {
            $hex = substr($hex, 0, -1);
        }

        return self::parse((string) hex2bin($hex));
    }

    public static function parse(string $bin): self
    {
        $resources = [];
        $len = strlen($bin);
        $o = 0;
        while ($o + 12 <= $len && substr($bin, $o, 4) === '8BIM') {
            $id = unpack('n', $bin, $o + 4)[1];
            $nameLen = ord($bin[$o + 6]);
            $p = $o + 6 + 1 + $nameLen;
            if ((1 + $nameLen) % 2 === 1) {
                $p++;
            }
            if ($p + 4 > $len) {
                break;
            }
            $size = unpack('N', $bin, $p)[1];
            $p += 4;
            if ($p + $size > $len) {
                break;
            }
            $resources[$id] ??= substr($bin, $p, $size);
            $o = $p + $size + ($size % 2);
        }

        return new self($resources);
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_keys($this->resources);
    }

    public function get(int $id): ?string
    {
        return $this->resources[$id] ?? null;
    }

    /**
     * The thumbnail resource (1036, or 1033 when absent): JPEG data plus the declared size.
     * The 28-byte header is: format, width, height, widthbytes, total size, compressed size (u32), bits, planes (u16).
     *
     * @return array{width: int, height: int, jpeg: string, bgr: bool}|null
     */
    public function thumbnail(): ?array
    {
        foreach ([self::THUMBNAIL => false, self::THUMBNAIL_OLD => true] as $id => $bgr) {
            $data = $this->resources[$id] ?? null;
            if ($data === null || strlen($data) <= 28) {
                continue;
            }
            $h = unpack('Nformat/Nwidth/Nheight', $data);
            if ($h['format'] !== 1) {
                throw new EpskitException('Photoshop thumbnail is not JPEG (format ' . $h['format'] . ')');
            }

            return ['width' => $h['width'], 'height' => $h['height'], 'jpeg' => substr($data, 28), 'bgr' => $bgr];
        }

        return null;
    }
}
