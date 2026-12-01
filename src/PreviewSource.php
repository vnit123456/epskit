<?php

declare(strict_types=1);

namespace Epskit;

/**
 * Where a preview image comes from. The rank orders sources of equal size (lower is preferred).
 */
enum PreviewSource: string
{
    /** The full-resolution raster of a Photoshop EPS (%ImageData). */
    case PhotoshopImage = 'photoshop-image';
    /** Thumbnail in the document XMP packet (Illustrator, InDesign…). */
    case Xmp = 'xmp';
    /** TIFF preview in the DOS EPS binary header. */
    case DosTiff = 'dos-tiff';
    /** Photoshop thumbnail image resource (1036 / 1033). */
    case PhotoshopThumbnail = 'photoshop-thumbnail';
    /** Device-independent EPSI preview (%%BeginPreview). */
    case Epsi = 'epsi';
    /** Windows Metafile preview in the DOS EPS binary header (listed only, not decoded). */
    case DosWmf = 'dos-wmf';

    public function rank(): int
    {
        return match ($this) {
            self::PhotoshopImage => 0,
            self::Xmp => 1,
            self::DosTiff => 2,
            self::PhotoshopThumbnail => 3,
            self::Epsi => 4,
            self::DosWmf => 5,
        };
    }
}
