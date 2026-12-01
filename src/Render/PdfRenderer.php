<?php

declare(strict_types=1);

namespace Epskit\Render;

/** Turns one page of a PDF document into a PNG or JPEG image. */
interface PdfRenderer
{
    public const PNG = 'png';
    public const JPEG = 'jpeg';

    /**
     * @param string $pdf the PDF file's bytes
     * @param float $dpi resolution: a page of W × H points becomes round(W·dpi/72) × round(H·dpi/72) pixels
     * @param string $format self::PNG or self::JPEG
     * @param int $page page number, from 1
     * @param int $quality JPEG quality, 1–100
     * @param int|null $maxWidth when the image would be wider, it is made smaller to fit (aspect ratio kept);
     *        it is never made larger than $dpi gives
     * @param int|null $maxHeight the same for the height
     * @param float $sharpen light sharpening of the result (see ImageSize::sharpen()), 0: none
     * @return string the image file's bytes (white background)
     */
    public function render(string $pdf, float $dpi = 160.0, string $format = self::PNG, int $page = 1, int $quality = 90,
        ?int $maxWidth = null, ?int $maxHeight = null, float $sharpen = 0.0): string;

    /**
     * The same for a PDF file, read by the renderer itself (only what the page needs, so large multi-page
     * documents do not have to be loaded into PHP).
     */
    public function renderFile(string $path, float $dpi = 160.0, string $format = self::PNG, int $page = 1, int $quality = 90,
        ?int $maxWidth = null, ?int $maxHeight = null, float $sharpen = 0.0): string;
}
