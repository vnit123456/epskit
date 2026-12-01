<?php

declare(strict_types=1);

namespace Epskit;

use Epskit\Pdf\PdfDevice;
use Epskit\PostScript\FontResources;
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
 * masks), smooth shadings (types 1–7), shading and tiling patterns, and text (drawn as outlines) in embedded
 * Type 1 / Type 3 fonts and CID-keyed fonts (Type 0 with CMaps, CIDFontType 0). Fonts that are not embedded
 * are drawn with substitute fonts (FontResources: bundled CMaps, fonts of the computer); each substitution is
 * listed in $result->warnings.
 */
final class EpsToPdf
{
    /**
     * @param FontResources|null $fontResources CMaps and substitute fonts for fonts that files use without
     *        embedding them; null: FontResources::default() (bundled CMaps, fonts found on this computer).
     *        new FontResources() turns substitution off (such text is then not drawn).
     * @param float|null $grayGamma write DeviceGray through the display curve sRGB(g^gamma) (1.8 is what
     *        Adobe applications and Ghostscript show), for renderers that map grey linearly; null: unchanged
     */
    public function __construct(
        private readonly ?Limits $limits = null,
        private readonly ?FontResources $fontResources = null,
        private readonly ?float $grayGamma = null,
    ) {
    }

    /**
     * Converts the file. Never stops the application: problems in the PostScript program end in a result
     * with complete = false, anything else in an EpskitException (see Guard).
     */
    public function convert(EpsFile $eps): PdfResult
    {
        $notices = [];
        $result = Guard::run(fn (): PdfResult => $this->convertUnguarded($eps), $notices);
        if ($notices === []) {
            return $result;
        }

        return new PdfResult($result->pdf, $result->complete, $result->failure,
            array_merge($result->warnings, array_map(static fn (string $n): string => 'php: ' . $n, $notices)), $result->counts, $result->milliseconds);
    }

    private function convertUnguarded(EpsFile $eps): PdfResult
    {
        $ps = $eps->postScript();
        // the program, its PDF and the data it decodes: about four times its size, checked before starting
        Limits::ensureMemory(4 * strlen($ps) + (24 << 20), sprintf('converting %d MB of PostScript', intdiv(strlen($ps), 1 << 20) + 1));
        // Illustrator stores private data after the last %%EOF: it is not part of the program.
        if (preg_match_all('/(?:^|[\r\n])%%EOF/', $ps, $m, PREG_OFFSET_CAPTURE) > 0) {
            $last = end($m[0]);
            $ps = substr($ps, 0, $last[1] + strlen($last[0]));
        }
        $device = new PdfDevice($this->grayGamma, $eps->iccProfile());
        // limits computed now, from the time and memory php.ini leaves at this point
        $vm = new Interpreter($device, $this->limits ?? new Limits(), $this->fontResources ?? FontResources::default());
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
