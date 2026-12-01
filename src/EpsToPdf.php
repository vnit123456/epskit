<?php

declare(strict_types=1);

namespace Epskit;

use Epskit\Pdf\PdfDevice;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\Limits;

/**
 * Converts an EPS file to a one-page PDF by running its PostScript program with the interpreter and
 * writing the painting operations to PDF. The page (MediaBox) is the EPS bounding box.
 *
 *   $result = (new EpsToPdf())->convert(EpsFile::fromFile('art.eps'));
 *   file_put_contents('art.pdf', $result->pdf);
 *
 * Written: paths, fills, strokes, clipping, colors (spot colors kept as Separation / DeviceN), images (raw, JPEG,
 * masks), smooth shadings (types 1–7), shading and tiling patterns, and text in embedded Type 1 / Type 3 fonts
 * (drawn as outlines). Not yet: text in fonts that are not embedded (listed in $result->warnings).
 */
final class EpsToPdf
{
    public function __construct(private readonly Limits $limits = new Limits())
    {
    }

    public function convert(EpsFile $eps): PdfResult
    {
        $ps = $eps->postScript();
        // Illustrator stores private data after the last %%EOF: it is not part of the program.
        if (preg_match_all('/(?:^|[\r\n])%%EOF/', $ps, $m, PREG_OFFSET_CAPTURE) > 0) {
            $last = end($m[0]);
            $ps = substr($ps, 0, $last[1] + strlen($last[0]));
        }
        $device = new PdfDevice();
        $vm = new Interpreter($device, $this->limits);
        $device->attach($vm);
        $t0 = microtime(true);
        $ok = $vm->run($ps);
        $box = $eps->boundingBox();
        if ($box === null || $box[2] <= $box[0] || $box[3] <= $box[1]) {
            $box = [0.0, 0.0, 612.0, 792.0];
        }
        $pdf = $device->finish($box);

        return new PdfResult($pdf, $ok, $vm->failure, array_values($vm->warnings + $device->warnings), $device->counts,
            (int) round((microtime(true) - $t0) * 1000));
    }
}
