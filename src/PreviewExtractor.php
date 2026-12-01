<?php

declare(strict_types=1);

namespace Epskit;

use Epskit\Image\JpegInfo;
use Epskit\Image\Raster;
use Epskit\Image\TiffReader;
use Epskit\Photoshop\ImageData;
use Epskit\Photoshop\ImageResources;

/**
 * Collects every preview stored in an EPS file, without interpreting PostScript:
 *
 *  - the full raster of a Photoshop EPS (%ImageData), JPEG or uncompressed;
 *  - the document XMP thumbnail (Illustrator, InDesign…);
 *  - the TIFF and WMF previews of the DOS EPS header;
 *  - the Photoshop thumbnail resource;
 *  - the EPSI bitmap preview.
 *
 * Usage:
 *   $set = (new PreviewExtractor())->extract(EpsFile::fromFile('art.eps'));
 *   $png = $set->best(200)?->toPng();
 */
final class PreviewExtractor
{
    public function __construct(private readonly int $maxPixels = 50_000_000)
    {
    }

    public function extract(EpsFile $eps): PreviewSet
    {
        $previews = [];
        $warnings = [];
        $ps = $eps->postScript();
        $maxPixels = $this->maxPixels;

        // Photoshop full image.
        try {
            $image = ImageData::fromPostScript($ps);
            if ($image !== null) {
                $model = $image->colorModel();
                if ($image->isJpeg()) {
                    // CMYK JPEG inside PostScript is not inverted: drop the Adobe marker so viewers and GD agree.
                    $previews[] = new Preview(PreviewSource::PhotoshopImage, $image->columns, $image->rows, 'jpeg', $model,
                        static fn (): string => JpegInfo::withoutAdobeInversion($image->jpeg()));
                } else {
                    $previews[] = new Preview(PreviewSource::PhotoshopImage, $image->columns, $image->rows, 'raw', $model,
                        static fn (): string => '',
                        static fn (int $limit): Raster => $image->raster(min($limit, $maxPixels), $image->duotonePalette()));
                }
            }
        } catch (EpskitException $e) {
            $warnings[] = 'photoshop-image: ' . $e->getMessage();
        }

        // XMP thumbnails (first packet only).
        foreach (Xmp::thumbnails($ps) as $t) {
            $data = $t['data'];
            $previews[] = new Preview(PreviewSource::Xmp, $t['width'], $t['height'], $t['format'], null, static fn (): string => $data);
        }

        // DOS EPS header previews.
        $tiff = $eps->dosTiff();
        if ($tiff !== null) {
            try {
                $info = TiffReader::info($tiff);
                $previews[] = new Preview(PreviewSource::DosTiff, $info['width'], $info['height'], 'tiff', null, static fn (): string => $tiff);
            } catch (EpskitException $e) {
                $warnings[] = 'dos-tiff: ' . $e->getMessage();
            }
        }
        $wmf = $eps->dosWmf();
        if ($wmf !== null) {
            $previews[] = new Preview(PreviewSource::DosWmf, 0, 0, 'wmf', null, static fn (): string => $wmf);
        }

        // Photoshop thumbnail resource.
        try {
            $thumb = ImageResources::fromPostScript($ps)?->thumbnail();
            if ($thumb !== null) {
                $jpeg = $thumb['jpeg'];
                $previews[] = new Preview(PreviewSource::PhotoshopThumbnail, $thumb['width'], $thumb['height'], 'jpeg', Raster::RGB,
                    static fn (): string => $jpeg, null, $thumb['bgr']);
            }
        } catch (EpskitException $e) {
            $warnings[] = 'photoshop-thumbnail: ' . $e->getMessage();
        }

        // EPSI.
        $epsi = Epsi::fromPostScript($ps);
        if ($epsi !== null) {
            $previews[] = new Preview(PreviewSource::Epsi, $epsi->width, $epsi->height, 'raw', Raster::GRAY,
                static fn (): string => '',
                static fn (int $limit): Raster => $epsi->raster(min($limit, $maxPixels)));
        }

        usort($previews, static fn (Preview $a, Preview $b): int => [$b->longSide(), $a->source->rank()] <=> [$a->longSide(), $b->source->rank()]);

        return new PreviewSet($previews, $warnings);
    }
}
