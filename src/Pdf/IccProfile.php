<?php

declare(strict_types=1);

namespace Epskit\Pdf;

/**
 * An ICC color profile: the color space the document's device colors are meant in. Photoshop (and
 * programs that place Photoshop images) store it in EPS files between %%BeginICCProfile and
 * %%EndICCProfile, as hex lines in comments. Only the header is checked; the profile itself is read by the
 * renderer (PDFium) when it is written into the PDF as an ICCBased color space.
 */
final class IccProfile
{
    /** Larger profiles are ignored (the largest common printing profiles are under 2 MB). */
    public const MAX_BYTES = 8 << 20;

    private const FAMILIES = ['CMYK' => ['DeviceCMYK', 4], 'RGB ' => ['DeviceRGB', 3], 'GRAY' => ['DeviceGray', 1]];

    /**
     * @param string $family DeviceCMYK, DeviceRGB or DeviceGray: the device colors the profile describes
     */
    private function __construct(public readonly string $data, public readonly string $family, public readonly int $components)
    {
    }

    /** The profile in these bytes, or null when they are not a CMYK, RGB or grey ICC profile. */
    public static function fromBytes(string $data): ?self
    {
        if (strlen($data) < 132 || substr($data, 36, 4) !== 'acsp') {
            return null;
        }
        $size = unpack('N', $data)[1];
        if ($size < 132 || $size > strlen($data) || $size > self::MAX_BYTES) {
            return null;
        }
        $family = self::FAMILIES[substr($data, 16, 4)] ?? null;

        return $family === null ? null : new self(substr($data, 0, $size), $family[0], $family[1]);
    }

    /**
     * The profile a PostScript file declares for its own colors, or null. A profile inside an embedded
     * document (%%BeginDocument, e.g. a Photoshop image placed in Illustrator) belongs to that image only and
     * is not used.
     */
    public static function fromPostScript(string $ps): ?self
    {
        $begin = strpos($ps, '%%BeginICCProfile:');
        if ($begin === false) {
            return null;
        }
        $doc = strpos($ps, '%%BeginDocument');
        if ($doc !== false && $doc < $begin) {
            return null;
        }
        $lineEnd = strcspn($ps, "\r\n", $begin);
        // %%BeginICCProfile: <name> <numberof> Hex
        if (preg_match('/\bHex\s*$/i', substr($ps, $begin, $lineEnd)) !== 1) {
            return null;
        }
        $start = $begin + $lineEnd;
        $end = strpos($ps, '%%EndICCProfile', $start);
        if ($end === false || $end - $start > 3 * self::MAX_BYTES) {
            return null;
        }
        $hex = (string) preg_replace('/[^0-9A-Fa-f]/', '', substr($ps, $start, $end - $start));
        if (strlen($hex) % 2 === 1) {
            $hex = substr($hex, 0, -1);
        }
        $bytes = @hex2bin($hex);

        return $bytes === false ? null : self::fromBytes($bytes);
    }
}
