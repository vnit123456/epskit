<?php

declare(strict_types=1);

namespace Epskit\Pdf;

use Epskit\Image\JpegInfo;
use Epskit\PostScript\Device;
use Epskit\PostScript\GraphicsState;
use Epskit\PostScript\ImageSamples;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\Ops\GraphicsOps;
use Epskit\PostScript\PsArray;
use Epskit\PostScript\PsDict;
use Epskit\PostScript\PsError;
use Epskit\PostScript\PsName;
use Epskit\PostScript\PsString;

/**
 * A Device that writes the painting operations as one PDF page.
 *
 * Paths are kept by the interpreter in device space, which is PDF user space here (points, origin at the
 * lower left), so fills and clips are written as they are. Strokes depend on the CTM (line width, dash,
 * joins), so they are written in user space inside "q <ctm> cm … Q". Consecutive operations that share
 * the same clipping path share one "q <clip> … Q" group.
 *
 * Colors keep their color space: Separation and DeviceN become PDF Separation / DeviceN spaces whose tint
 * transform is sampled into a PDF function; Indexed lookup tables are copied; CIE-based Lab becomes PDF Lab.
 * Images become image XObjects (JPEG data is copied unchanged). Shadings and patterns come later.
 */
final class PdfDevice implements Device
{
    private ?Interpreter $vm = null;
    private PdfWriter $w;
    private string $content = '';
    private ?string $clipKey = null;
    /** @var array<string, int> resource name → object number */
    private array $xobjects = [];
    /** @var array<string, string> resource name → color space object */
    private array $colorSpaces = [];
    // Caches are keyed by the PostScript objects themselves (WeakMap): an object id can be reused by a new
    // object once the old one is freed, which would return the wrong PDF object.
    /** @var array<string, string> color space family → PDF name, for spaces given by name */
    private array $csCache = [];
    /** @var \WeakMap<\Epskit\PostScript\ArrBuf, array<string, string>> color space array → PDF color space, per offset:length */
    private \WeakMap $csArrayCache;
    /** @var \WeakMap<PsDict, int> shading dictionary → PDF shading object */
    private \WeakMap $shadingCache;
    /** @var array<string, string> ExtGState resource name → dictionary */
    private array $extGStates = [];
    /** @var array<string, int> content of a tint function → its object (identical functions are written once) */
    private array $functionIds = [];
    /** @var array<string, int> resource name → shading object */
    private array $shadings = [];
    /** @var array<string, int> resource name → pattern object */
    private array $patterns = [];
    /** @var \WeakMap<PsDict, string|null> PostScript pattern dict → resource name (null while its cell is being drawn) */
    private \WeakMap $patternCache;
    /** @var list<array{string, ?string}> saved content and clip state while a pattern cell is captured */
    private array $captures = [];
    /** The page's resource dictionary (written by finish()). */
    private int $resourcesId;
    /** @var array<int, int> tiling pattern object → its own resource dictionary object (written by finish()) */
    private array $patternResourceIds = [];
    /** @var array<string, string> */
    public array $warnings = [];
    /** @var array<string, int> */
    public array $counts = ['fill' => 0, 'stroke' => 0, 'image' => 0, 'shading' => 0, 'page' => 0];

    /** Resource object of the grey Separation space used for grey shadings and JPEG images (gray display curve). */
    private ?string $grayCs = null;
    /** The ICCBased color space of $profile, once written. */
    private ?string $iccCs = null;
    /** The grey display curve in use: none when the file's own profile describes its grey. */
    private readonly ?float $gamma;

    /**
     * @param float|null $grayGamma when set, DeviceGray values g are written as sRGB(g^gamma): the display
     *        curve of Adobe applications and Ghostscript (gamma 1.8), for renderers that map grey linearly
     *        (PDFium). Thumbnailer uses 1.8; null keeps the values unchanged (a faithful PDF).
     * @param IccProfile|null $profile the file's own color profile: its device family (CMYK, RGB or grey) is
     *        written as an ICCBased space with it, so colors and images look as in the program that made them
     */
    public function __construct(private readonly ?float $grayGamma = null, private readonly ?IccProfile $profile = null)
    {
        $this->gamma = $profile !== null && $profile->family === 'DeviceGray' ? null : $grayGamma;
        $this->w = new PdfWriter();
        $this->resourcesId = $this->w->reserve();
        $this->csArrayCache = new \WeakMap();
        $this->shadingCache = new \WeakMap();
        $this->patternCache = new \WeakMap();
    }

    public function attach(Interpreter $vm): void
    {
        $this->vm = $vm;
    }

    public function fill(GraphicsState $gs, bool $evenOdd): void
    {
        if ($gs->path === []) {
            return;
        }
        $color = $this->color($gs, false);
        if ($color === null) {
            return;
        }
        $this->enterClip($gs);
        $this->content .= $color . self::pathOps($gs->path) . ($evenOdd ? "f*\n" : "f\n");
        $this->counts['fill']++;
    }

    public function stroke(GraphicsState $gs): void
    {
        if ($gs->path === []) {
            return;
        }
        try {
            $inv = GraphicsOps::invert($gs->ctm);
        } catch (PsError) {
            return; // degenerate CTM: nothing visible
        }
        $color = $this->color($gs, true);
        if ($color === null) {
            return;
        }
        $this->enterClip($gs);
        $user = [];
        foreach ($gs->path as $seg) {
            $s = [$seg[0]];
            for ($i = 1; $i + 1 < count($seg); $i += 2) {
                [$x, $y] = GraphicsOps::transform($inv, $seg[$i], $seg[$i + 1]);
                $s[] = $x;
                $s[] = $y;
            }
            $user[] = $s;
        }
        $dash = '[' . implode(' ', array_map(static fn ($d) => PdfWriter::num($d), $gs->dash)) . '] ' . PdfWriter::num($gs->dashOffset) . " d\n";
        // stroke adjustment is part of the PDF graphics state only through an ExtGState
        $sa = $gs->strokeAdjust ? 'SA1' : 'SA0';
        $this->extGStates[$sa] = $gs->strokeAdjust ? '<< /SA true >>' : '<< /SA false >>';
        $this->content .= "q\n" . self::matrix($gs->ctm) . " cm\n/$sa gs "
            . PdfWriter::num($gs->lineWidth) . ' w ' . $gs->lineCap . ' J ' . $gs->lineJoin . ' j ' . PdfWriter::num($gs->miterLimit) . " M\n"
            . $dash . $color . self::pathOps($user) . "S\nQ\n";
        $this->counts['stroke']++;
    }

    public function image(GraphicsState $gs, array $image): void
    {
        $this->counts['image']++;
        try {
            // PDF draws an image in the unit square with its first row at the top: [w 0 0 -h 0 h] maps that
            // square to image space, PostScript's ImageMatrix maps user space to image space.
            $placement = GraphicsOps::multiply(
                GraphicsOps::multiply([(float) $image['width'], 0.0, 0.0, -(float) $image['height'], 0.0, (float) $image['height']], GraphicsOps::invert($image['matrix'])),
                $gs->ctm,
            );
        } catch (PsError) {
            return; // singular image matrix: nothing visible
        }
        $color = '';
        if ($image['mask']) {
            $color = $this->color($gs, false);
            if ($color === null) {
                return;
            }
        }
        $id = $this->imageObject($image);
        if ($id === null) {
            return;
        }
        $name = 'Im' . $id;
        $this->xobjects[$name] = $id;
        $this->enterClip($gs);
        $this->content .= "q\n" . $color . self::matrix($placement) . " cm\n/$name Do\nQ\n";
    }

    /** shfill: paints a shading in the current user space, through the clip. */
    public function shading(GraphicsState $gs, PsDict $shading): void
    {
        $this->counts['shading']++;
        $id = $this->shadingObject($shading);
        if ($id === null) {
            return;
        }
        $name = array_search($id, $this->shadings, true);
        if ($name === false) {
            $name = 'Sh' . $id;
            $this->shadings[$name] = $id;
        }
        $this->enterClip($gs);
        $this->content .= "q\n" . self::matrix($gs->ctm) . " cm\n/$name sh\nQ\n";
    }

    public function showPage(): void
    {
        $this->counts['page']++; // an EPS is one page: drawing after showpage stays on it
    }

    /** The PDF file for the drawing, with the given MediaBox [llx, lly, urx, ury] in points. */
    public function finish(array $mediaBox, string $producer = 'epskit'): string
    {
        $content = $this->content . ($this->clipKey !== null && $this->clipKey !== '' ? "Q\n" : '');
        $this->clipKey = null;
        $w = $this->w;
        $catalog = $w->reserve();
        $pages = $w->reserve();
        $page = $w->reserve();
        $contents = $w->addStream($content);
        $w->set($this->resourcesId, $this->resources(null));
        foreach ($this->patternResourceIds as $patternId => $resId) {
            $w->set($resId, $this->resources($patternId));
        }
        $box = '[' . implode(' ', array_map(static fn ($v) => PdfWriter::num((float) $v), $mediaBox)) . ']';
        $w->set($page, "<< /Type /Page /Parent $pages 0 R /MediaBox $box /Resources {$this->resourcesId} 0 R /Contents $contents 0 R >>");
        $w->set($pages, "<< /Type /Pages /Kids [$page 0 R] /Count 1 >>");
        $w->set($catalog, "<< /Type /Catalog /Pages $pages 0 R >>");
        $info = $w->add('<< /Producer ' . PdfWriter::str($producer) . ' >>');

        return $w->output($catalog, $info);
    }

    /** A resource dictionary with everything written so far, except the pattern $without. */
    private function resources(?int $without): string
    {
        $refs = static fn (array $list): string => implode('', array_map(static fn ($n, $id) => " /$n $id 0 R", array_keys($list), $list));
        $res = '';
        if ($this->xobjects !== []) {
            $res .= ' /XObject <<' . $refs($this->xobjects) . ' >>';
        }
        if ($this->colorSpaces !== []) {
            $res .= ' /ColorSpace <<' . implode('', array_map(static fn ($n, $o) => " /$n $o", array_keys($this->colorSpaces), $this->colorSpaces)) . ' >>';
        }
        if ($this->shadings !== []) {
            $res .= ' /Shading <<' . $refs($this->shadings) . ' >>';
        }
        if ($this->extGStates !== []) {
            $res .= ' /ExtGState <<' . implode('', array_map(static fn ($n, $o) => " /$n $o", array_keys($this->extGStates), $this->extGStates)) . ' >>';
        }
        $patterns = array_filter($this->patterns, static fn (int $id): bool => $id !== $without);
        if ($patterns !== []) {
            $res .= ' /Pattern <<' . $refs($patterns) . ' >>';
        }

        return "<<$res >>";
    }

    /** The raw content stream so far (for tests). */
    public function content(): string
    {
        return $this->content;
    }

    /** Opens (or keeps) the clipping group matching the graphics state's clip. */
    private function enterClip(GraphicsState $gs): void
    {
        $key = $gs->clip === [] ? '' : md5(serialize($gs->clip));
        if ($key === ($this->clipKey ?? '')) {
            $this->clipKey = $key;

            return;
        }
        if ($this->clipKey !== null && $this->clipKey !== '') {
            $this->content .= "Q\n";
        }
        if ($key !== '') {
            $this->content .= "q\n";
            foreach ($gs->clip as [$path, $evenOdd]) {
                $this->content .= self::pathOps($path) . ($evenOdd ? "W* n\n" : "W n\n");
            }
        }
        $this->clipKey = $key;
    }

    /** Color operators for the current color, or null (and a warning) when it cannot be written yet. */
    private function color(GraphicsState $gs, bool $stroke): ?string
    {
        if ($gs->family === 'Pattern') {
            return $this->patternColor($gs, $stroke);
        }
        $simple = ['DeviceGray' => ['g', 'G'], 'DeviceRGB' => ['rg', 'RG'], 'DeviceCMYK' => ['k', 'K']][$gs->family] ?? null;
        $components = $gs->family === 'DeviceGray' ? [$this->gray((float) ($gs->color[0] ?? 0))] : $gs->color;
        $values = implode(' ', array_map(static fn ($c) => PdfWriter::num((float) $c), $components));
        if ($simple !== null) {
            if ($this->profile !== null && $gs->family === $this->profile->family) {
                return $this->iccColor($values, $stroke);
            }

            return $values . ' ' . $simple[$stroke ? 1 : 0] . "\n";
        }
        $cs = $this->colorSpace($gs->colorSpace);
        if ($cs[0] === '/') {
            // a device family stands in for this space: convert the color
            [$space, $v] = GraphicsOps::colorAsRgbOrCmyk($this->vm(), $gs);
            if ($space === 'gray') {
                $v = [$this->gray((float) ($v[0] ?? 0))];
            }
            $v = array_map(static fn ($c) => PdfWriter::num(max(0.0, min(1.0, (float) $c))), $v);
            if ($this->profile !== null && $this->profile->family === (['gray' => 'DeviceGray', 'rgb' => 'DeviceRGB'][$space] ?? 'DeviceCMYK')) {
                return $this->iccColor(implode(' ', $v), $stroke);
            }

            return implode(' ', $v) . ' ' . match ($space) {
                'gray' => $stroke ? 'G' : 'g',
                'rgb' => $stroke ? 'RG' : 'rg',
                default => $stroke ? 'K' : 'k',
            } . "\n";
        }
        $name = $this->colorSpaceResource($cs);

        return "/$name " . ($stroke ? 'CS ' : 'cs ') . $values . ($stroke ? " SCN\n" : " scn\n");
    }

    /** Color operators for values in the file's own profile (an ICCBased space). */
    private function iccColor(string $values, bool $stroke): string
    {
        return '/' . $this->colorSpaceResource($this->withProfile('/' . $this->profile?->family)) . ($stroke ? ' CS ' : ' cs ') . $values . ($stroke ? " SCN
" : " scn
");
    }

    /**
     * The space to write for a device space: the ICCBased space of the file's profile when it describes
     * that family, else the device space itself.
     */
    private function withProfile(string $csPdf): string
    {
        if ($this->profile === null || $csPdf !== '/' . $this->profile->family) {
            return $csPdf;
        }

        return $this->iccCs ??= '[/ICCBased ' . $this->w->addStream($this->profile->data,
            '/N ' . $this->profile->components . ' /Alternate /' . $this->profile->family) . ' 0 R]';
    }

    private function colorSpaceResource(string $object): string
    {
        $name = array_search($object, $this->colorSpaces, true);
        if ($name === false) {
            $name = 'CS' . (count($this->colorSpaces) + 1);
            $this->colorSpaces[$name] = $object;
        }

        return $name;
    }

    /**
     * The PDF form of a PostScript color space: a device name (/DeviceRGB…) or an array object.
     * CIE-based spaces other than Lab are approximated by the device space with the same number of components.
     */
    private function colorSpace(mixed $cs, int $depth = 0): string
    {
        if ($depth > 4) {
            return '/DeviceGray';
        }
        $family = GraphicsOps::familyOf($cs);
        $key = $cs instanceof PsArray ? $cs->off . ':' . $cs->len : $family;
        $cached = $cs instanceof PsArray ? ($this->csArrayCache[$cs->buf][$key] ?? null) : ($this->csCache[$key] ?? null);
        if ($cached !== null) {
            return $cached;
        }
        try {
            $pdf = match ($family) {
                'DeviceGray', 'DeviceRGB', 'DeviceCMYK' => '/' . $family,
                'CIEBasedA', 'CalGray' => '/DeviceGray',
                'CIEBasedABC' => self::labOf($cs) ?? '/DeviceRGB',
                'CIEBasedDEF' => '/DeviceRGB',
                'CIEBasedDEFG' => '/DeviceCMYK',
                'Indexed' => $this->indexed($cs, $depth),
                'Separation' => $this->separation($cs, $depth),
                'DeviceN' => $this->deviceN($cs, $depth),
                default => '/DeviceGray',
            };
        } catch (PsError $e) {
            $this->warnings['colorspace'] = 'color space ' . $family . ' approximated: ' . $e->getMessage();
            $pdf = '/DeviceGray';
        }

        if ($cs instanceof PsArray) {
            $entries = $this->csArrayCache[$cs->buf] ?? [];
            $entries[$key] = $pdf;
            $this->csArrayCache[$cs->buf] = $entries;
        } else {
            $this->csCache[$key] = $pdf;
        }

        return $pdf;
    }

    /** The PDF Lab space for Photoshop-style CIEBasedABC Lab spaces (RangeABC [0 100 -128 128 -128 128]). */
    private static function labOf(mixed $cs): ?string
    {
        $d = $cs instanceof PsArray && $cs->len > 1 ? $cs->get(1) : null;
        $range = $d instanceof PsDict ? ($d->vals['RangeABC'] ?? null) : null;
        if (!$range instanceof PsArray || $range->len !== 6 || (float) $range->get(1) != 100.0 || (float) $range->get(2) != -128.0) {
            return null;
        }
        $wp = $d->vals['WhitePoint'] ?? null;
        $white = $wp instanceof PsArray && $wp->len === 3 ? implode(' ', array_map(static fn ($v) => PdfWriter::num((float) $v), $wp->items())) : '0.9642 1 0.8249';

        return "[/Lab << /WhitePoint [$white] /Range [-128 127 -128 127] >>]";
    }

    private function indexed(PsArray $cs, int $depth): string
    {
        $base = $cs->get(1);
        $hival = $cs->get(2);
        $lookup = $cs->get(3);
        if (!is_int($hival) || $hival < 0 || $hival > 4095) {
            throw new PsError('rangecheck');
        }
        $basePdf = $this->colorSpace($base, $depth + 1);
        $n = GraphicsOps::componentCount($base);
        if ($lookup instanceof PsString) {
            $table = str_pad(substr($lookup->value(), 0, ($hival + 1) * $n), ($hival + 1) * $n, "\0");
            if ($basePdf === '/DeviceGray' && $this->gamma !== null) {
                $table = implode('', array_map(fn (string $b): string => chr((int) round($this->gray(ord($b) / 255) * 255)), str_split($table)));
            }
        } else {
            [$lo, $hi] = self::componentRange($basePdf, $n);
            $table = '';
            for ($i = 0; $i <= $hival; $i++) {
                $vals = $this->callTint($lookup, [$i], $n);
                if ($basePdf === '/DeviceGray') {
                    $vals = [$this->gray($vals[0] ?? 0.0)];
                }
                foreach ($vals as $k => $v) {
                    $table .= chr((int) round(max(0.0, min(1.0, ($v - $lo[$k]) / max(1e-9, $hi[$k] - $lo[$k]))) * 255));
                }
            }
        }

        return '[/Indexed ' . $this->withProfile($basePdf) . " $hival <" . bin2hex($table) . '>]';
    }

    private function separation(PsArray $cs, int $depth): string
    {
        $name = $cs->get(1);
        $n = $name instanceof PsName ? $name->name : ($name instanceof PsString ? $name->value() : 'Unnamed');
        [$altPdf, $fn] = $this->tintFunction($cs->get(3), [$n], $cs->get(2), $depth);

        return '[/Separation ' . PdfWriter::name($n) . ' ' . $this->withProfile($altPdf) . " $fn 0 R]";
    }

    private function deviceN(PsArray $cs, int $depth): string
    {
        $names = $cs->get(1);
        if (!$names instanceof PsArray || $names->len === 0) {
            throw new PsError('rangecheck');
        }
        $list = array_map(static fn ($v) => $v instanceof PsName ? $v->name : ($v instanceof PsString ? $v->value() : 'Unnamed'), $names->items());
        [$altPdf, $fn] = $this->tintFunction($cs->get(3), $list, $cs->get(2), $depth);

        return '[/DeviceN [' . implode(' ', array_map([PdfWriter::class, 'name'], $list)) . '] ' . $this->withProfile($altPdf) . " $fn 0 R]";
    }

    /**
     * The alternate space and a sampled PDF function for a tint transform. When the PostScript procedure
     * cannot be evaluated on its own (some files carry a placeholder that must never run), the colorants
     * are mapped directly: process colorant names to DeviceCMYK, anything else to grey.
     *
     * @param list<string> $names
     * @return array{string, int}
     */
    private function tintFunction(mixed $tint, array $names, mixed $alt, int $depth): array
    {
        $altPdf = $this->colorSpace($alt, $depth + 1);
        $grayAlt = $altPdf === '/DeviceGray';
        try {
            return [$altPdf, $this->sampledFunction(count($names), $altPdf, GraphicsOps::componentCount($alt),
                fn (array $in, int $nOut): array => $grayAlt ? [$this->gray($this->callTint($tint, $in, $nOut)[0] ?? 0.0)] : $this->callTint($tint, $in, $nOut))];
        } catch (PsError $e) {
            $this->warnings['tint'] = 'a tint transform could not be evaluated; colorants mapped by name';
        }
        $process = ['Cyan' => 0, 'Magenta' => 1, 'Yellow' => 2, 'Black' => 3];
        if (array_diff($names, array_keys($process)) === []) {
            return ['/DeviceCMYK', $this->sampledFunction(count($names), '/DeviceCMYK', 4, static function (array $in) use ($names, $process): array {
                $cmyk = [0.0, 0.0, 0.0, 0.0];
                foreach ($names as $i => $n) {
                    $cmyk[$process[$n]] = max($cmyk[$process[$n]], $in[$i]);
                }

                return $cmyk;
            })];
        }

        return ['/DeviceGray', $this->sampledFunction(count($names), '/DeviceGray', 1, fn (array $in): array => [$this->gray(1.0 - max($in))])];
    }

    /**
     * A Type 0 (sampled) PDF function; returns its object number.
     *
     * @param \Closure(list<float>, int): list<float> $eval
     */
    private function sampledFunction(int $nIn, string $altPdf, int $nOut, \Closure $eval): int
    {
        [$lo, $hi] = self::componentRange($altPdf, $nOut);
        $clamp = static fn (float $v, int $c): float => max($lo[$c], min($hi[$c], $v));
        if ($nIn === 1) {
            // Most tint transforms are linear (a spot color as a fraction of its process equivalent): five
            // evaluations then give an exact Type 2 function instead of 256 samples.
            $points = [];
            foreach ([0.0, 0.25, 0.5, 0.75, 1.0] as $t) {
                $points[] = array_map('floatval', $eval([$t], $nOut));
            }
            $linear = true;
            foreach ([1 => 0.25, 2 => 0.5, 3 => 0.75] as $p => $t) {
                for ($c = 0; $c < $nOut; $c++) {
                    $expected = ($points[0][$c] ?? 0.0) + $t * (($points[4][$c] ?? 0.0) - ($points[0][$c] ?? 0.0));
                    if (abs(($points[$p][$c] ?? 0.0) - $expected) > 1e-4) {
                        $linear = false;
                        break 2;
                    }
                }
            }
            if ($linear) {
                $c0 = $c1 = [];
                for ($c = 0; $c < $nOut; $c++) {
                    $c0[] = PdfWriter::num($clamp($points[0][$c] ?? 0.0, $c));
                    $c1[] = PdfWriter::num($clamp($points[4][$c] ?? 0.0, $c));
                }

                return $this->dedupe('<< /FunctionType 2 /Domain [0 1] /C0 [' . implode(' ', $c0) . '] /C1 [' . implode(' ', $c1) . '] /N 1 >>');
            }
        }
        $k = $nIn === 1 ? 256 : max(2, (int) floor(4096 ** (1 / $nIn)));
        $total = $k ** $nIn;
        $data = '';
        for ($i = 0; $i < $total; $i++) {
            $rest = $i;
            $in = [];
            for ($d = 0; $d < $nIn; $d++) { // the first input varies fastest
                $in[] = ($rest % $k) / ($k - 1);
                $rest = intdiv($rest, $k);
            }
            foreach ($eval($in, $nOut) as $c => $v) {
                $data .= chr((int) round(max(0.0, min(1.0, ($v - $lo[$c]) / max(1e-9, $hi[$c] - $lo[$c]))) * 255));
            }
        }
        $range = [];
        for ($c = 0; $c < $nOut; $c++) {
            $range[] = PdfWriter::num($lo[$c]) . ' ' . PdfWriter::num($hi[$c]);
        }
        $dict = '/FunctionType 0 /Domain [' . rtrim(str_repeat('0 1 ', $nIn)) . '] /Range [' . implode(' ', $range) . '] /Size ['
            . rtrim(str_repeat($k . ' ', $nIn)) . '] /BitsPerSample 8';
        $key = 'S' . md5($dict . "\0" . $data);

        return $this->functionIds[$key] ??= $this->w->addStream($data, $dict);
    }

    /** Writes a small object once: identical tint functions share one object. */
    private function dedupe(string $object): int
    {
        return $this->functionIds['O' . $object] ??= $this->w->add($object);
    }

    /**
     * Runs a tint transform or Indexed lookup procedure on its own operand stack and returns its $n results.
     * Any PostScript error (or a stop) inside it becomes a PsError here and leaves the program's state alone.
     *
     * @param list<float|int> $inputs
     * @return list<float>
     */
    private function callTint(mixed $proc, array $inputs, int $n): array
    {
        $vm = $this->vm();
        $saved = $vm->o;
        $vm->o = $inputs;
        try {
            $vm->callProc($proc);
            if (count($vm->o) < $n) {
                throw new PsError('stackunderflow');
            }
            $vals = [];
            foreach (array_slice($vm->o, -$n) as $v) {
                if (!is_int($v) && !is_float($v)) {
                    throw new PsError('typecheck');
                }
                $vals[] = (float) $v;
            }

            return $vals;
        } catch (\Epskit\PostScript\Signal $s) {
            if ($s->kind !== \Epskit\PostScript\Signal::STOP) {
                throw $s;
            }
            throw new PsError('undefinedresult', 'tint transform failed');
        } finally {
            $vm->o = $saved;
        }
    }

    /** @return array{list<float>, list<float>} the component ranges of a PDF color space */
    private static function componentRange(string $pdfSpace, int $n): array
    {
        if (str_starts_with($pdfSpace, '[/Lab')) {
            return [[0.0, -128.0, -128.0], [100.0, 127.0, 127.0]];
        }

        return [array_fill(0, $n, 0.0), array_fill(0, $n, 1.0)];
    }

    /**
     * Writes an image XObject and returns its object number.
     *
     * @param array<string, mixed> $img
     */
    private function imageObject(array $img): ?int
    {
        $w = $img['width'];
        $h = $img['height'];
        $dict = "/Type /XObject /Subtype /Image /Width $w /Height $h";
        $decode = $img['decode'] ?? null;
        $bpc = $img['bitsPerComponent'];
        if ($img['mask']) {
            $dict .= ' /ImageMask true /BitsPerComponent 1';
        } else {
            $csPdf = $this->colorSpace($img['colorSpace']);
            $grayCurve = $csPdf === '/DeviceGray' && $this->gamma !== null;
            if ($grayCurve && $img['jpeg'] !== null) {
                $csPdf = $this->grayColorSpace();
            } elseif ($grayCurve) {
                // samples stay as they are; an Indexed table applies Decode and the display curve
                if ($bpc === 16 || $bpc === 12) {
                    $img['data'] = ImageSamples::to8((string) $img['data'], $w, $h, $bpc);
                    $bpc = 8;
                }
                $n = 1 << $bpc;
                [$d0, $d1] = $decode !== null && count($decode) >= 2 ? [(float) $decode[0], (float) $decode[1]] : [0.0, 1.0];
                $table = '';
                for ($s = 0; $s < $n; $s++) {
                    $table .= chr((int) round($this->gray($d0 + $s * ($d1 - $d0) / ($n - 1)) * 255));
                }
                $csPdf = '[/Indexed /DeviceGray ' . ($n - 1) . ' <' . bin2hex($table) . '>]';
                $decode = null;
            }
            $dict .= ' /ColorSpace ' . $this->withProfile($csPdf);
        }
        if ($img['jpeg'] !== null) {
            $jpeg = JpegInfo::withoutAdobeInversion($img['jpeg']);
            $info = JpegInfo::read($jpeg);
            if ($info === null) {
                $this->warnings['jpeg'] = 'an image had damaged JPEG data and was skipped';

                return null;
            }
            $dict = str_replace(" /Width $w /Height $h", ' /Width ' . $info['width'] . ' /Height ' . $info['height'], $dict);
            if (!$img['mask']) {
                $dict .= ' /BitsPerComponent 8';
            }
            if ($decode !== null) {
                $dict .= ' /Decode [' . implode(' ', array_map(static fn ($v) => PdfWriter::num($v), $decode)) . ']';
            }
            $dict .= ' /Filter /DCTDecode';

            return $this->w->add('<< ' . $dict . ' /Length ' . strlen($jpeg) . " >>\nstream\n" . $jpeg . "\nendstream");
        }
        $data = (string) $img['data'];
        if ($bpc === 12) {
            $data = ImageSamples::to8($data, $w * $img['components'], $h, 12);
            $bpc = 8;
        }
        if (!$img['mask']) {
            $dict .= ' /BitsPerComponent ' . $bpc;
        }
        if ($decode !== null) {
            $dict .= ' /Decode [' . implode(' ', array_map(static fn ($v) => PdfWriter::num($v), $decode)) . ']';
        }
        if (isset($img['stencil']) && is_array($img['stencil'])) {
            $maskId = $this->imageObject($img['stencil']);
            if ($maskId !== null) {
                $dict .= " /Mask $maskId 0 R";
            }
        }
        if (isset($img['maskColor']) && is_array($img['maskColor'])) {
            $mc = $img['maskColor'];
            $ranges = count($mc) === 2 * $img['components'] ? $mc : array_merge(...array_map(static fn ($v) => [$v, $v], $mc));
            $dict .= ' /Mask [' . implode(' ', $ranges) . ']';
        }

        return $this->w->addStream($data, $dict);
    }

    // ------------------------------------------------------------------ patterns and shadings

    /** Color operators selecting the current pattern (colored, or uncolored over its underlying space). */
    private function patternColor(GraphicsState $gs, bool $stroke): ?string
    {
        $pattern = $gs->pattern;
        if ($pattern === null) {
            return null; // no pattern selected: nothing is painted
        }
        $name = $this->patternResource($pattern);
        if ($name === null) {
            return null;
        }
        $uncolored = ($pattern->vals['PaintType'] ?? 1) === 2 && $pattern->vals['PatternType'] === 1;
        if ($uncolored) {
            $base = $gs->colorSpace instanceof PsArray && $gs->colorSpace->len > 1 ? $gs->colorSpace->get(1) : PsName::lit('DeviceGray');
            $cs = $this->colorSpaceResource('[/Pattern ' . $this->colorSpace($base) . ']');
            $values = implode(' ', array_map(static fn ($c) => PdfWriter::num((float) $c), $gs->color));

            return "/$cs " . ($stroke ? 'CS ' : 'cs ') . $values . " /$name " . ($stroke ? 'SCN' : 'scn') . "\n";
        }

        return '/Pattern ' . ($stroke ? 'CS' : 'cs') . " /$name " . ($stroke ? 'SCN' : 'scn') . "\n";
    }

    /** The resource name of a PDF pattern made from a PostScript pattern dictionary (from makepattern). */
    private function patternResource(PsDict $pattern): ?string
    {
        if ($this->patternCache->offsetExists($pattern)) {
            return $this->patternCache[$pattern]; // null while its own cell is being drawn (recursive use)
        }
        $this->patternCache[$pattern] = null;
        $impl = $pattern->vals['Implementation'] ?? null;
        $matrix = $impl instanceof PsArray && $impl->len === 6 ? $this->vm()->matrixValues($impl) : [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $type = $pattern->vals['PatternType'] ?? null;
        try {
            if ($type === 2) {
                $sh = $pattern->vals['Shading'] ?? null;
                $shId = $sh instanceof PsDict ? $this->shadingObject($sh) : null;
                if ($shId === null) {
                    return null;
                }
                $id = $this->w->add("<< /Type /Pattern /PatternType 2 /Shading $shId 0 R /Matrix [" . self::matrix($matrix) . '] >>');
            } elseif ($type === 1) {
                $id = $this->tilingPattern($pattern, $matrix);
            } else {
                throw new PsError('rangecheck', 'PatternType');
            }
        } catch (PsError $e) {
            $this->warnings['pattern'] = 'a pattern could not be converted: ' . $e->getMessage();

            return null;
        }
        $name = 'P' . $id;
        $this->patterns[$name] = $id;

        return $this->patternCache[$pattern] = $name;
    }

    /** A PDF tiling pattern whose cell is drawn by running the PaintProc in pattern space. */
    private function tilingPattern(PsDict $pattern, array $matrix): int
    {
        $num = static fn (string $k) => is_int($pattern->vals[$k] ?? null) || is_float($pattern->vals[$k] ?? null) ? (float) $pattern->vals[$k] : throw new PsError('rangecheck', $k);
        $bbox = $pattern->vals['BBox'] ?? null;
        if (!$bbox instanceof PsArray || $bbox->len !== 4) {
            throw new PsError('rangecheck', 'BBox');
        }
        $xStep = $num('XStep');
        $yStep = $num('YStep');
        $paintProc = $pattern->vals['PaintProc'] ?? throw new PsError('undefined', 'PaintProc');
        $vm = $this->vm();
        $savedGs = $vm->gs;
        $savedStack = $vm->o;
        $savedGstack = $vm->gstack;
        $vm->gs = new GraphicsState();
        $vm->gstack = [];
        $this->captures[] = [$this->content, $this->clipKey];
        $this->content = '';
        $this->clipKey = null;
        try {
            $vm->o = [$pattern];
            $vm->callProc($paintProc);
        } catch (\Epskit\PostScript\Signal $s) {
            if ($s->kind !== \Epskit\PostScript\Signal::STOP) {
                throw $s;
            }
            $this->warnings['pattern-cell'] = 'a pattern cell stopped on an error';
        } finally {
            $cell = $this->content . ($this->clipKey !== null && $this->clipKey !== '' ? "Q\n" : '');
            [$this->content, $this->clipKey] = array_pop($this->captures);
            $vm->gs = $savedGs;
            $vm->o = $savedStack;
            $vm->gstack = $savedGstack;
        }
        // A pattern gets its own resource dictionary, without itself (some readers recurse into resources).
        $resId = $this->w->reserve();
        $dict = '/Type /Pattern /PatternType 1 /PaintType ' . (($pattern->vals['PaintType'] ?? 1) === 2 ? 2 : 1)
            . ' /TilingType ' . (int) ($pattern->vals['TilingType'] ?? 1)
            . ' /BBox [' . implode(' ', array_map(static fn ($v) => PdfWriter::num((float) $v), $bbox->items())) . ']'
            . ' /XStep ' . PdfWriter::num($xStep) . ' /YStep ' . PdfWriter::num($yStep)
            . ' /Matrix [' . self::matrix($matrix) . "] /Resources $resId 0 R";
        $id = $this->w->addStream($cell, $dict);
        $this->patternResourceIds[$id] = $resId;

        return $id;
    }

    /** A PDF shading object from a PostScript shading dictionary (ShadingType 1–7); null if it cannot be written. */
    private function shadingObject(PsDict $sh): ?int
    {
        if (isset($this->shadingCache[$sh])) {
            return $this->shadingCache[$sh];
        }
        try {
            $type = $sh->vals['ShadingType'] ?? null;
            if (!is_int($type) || $type < 1 || $type > 7) {
                throw new PsError('rangecheck', 'ShadingType');
            }
            $csObj = $sh->vals['ColorSpace'] ?? throw new PsError('undefined', 'ColorSpace');
            $csPdf = $this->colorSpace($csObj);
            $dict = "/ShadingType $type /ColorSpace " . $this->withProfile($csPdf === '/DeviceGray' ? $this->grayColorSpace() : $csPdf);
            foreach (['Background', 'BBox', 'AntiAlias', 'Domain', 'Matrix', 'Coords', 'Extend', 'Decode', 'BitsPerCoordinate', 'BitsPerComponent', 'BitsPerFlag', 'VerticesPerRow'] as $k) {
                if (isset($sh->vals[$k]) && ($k !== 'Matrix' || $type === 1)) {
                    $dict .= ' /' . $k . ' ' . self::value($sh->vals[$k]);
                }
            }
            if (isset($sh->vals['Function'])) {
                $dict .= ' /Function ' . $this->functionObject($sh->vals['Function']);
            }
            if ($type <= 3) {
                $id = $this->w->add('<< ' . $dict . ' >>');
            } else {
                [$extra, $data] = $this->meshData($sh, $type, isset($sh->vals['Function']) ? 1 : GraphicsOps::componentCount($csObj));
                $id = $this->w->addStream($data, $dict . $extra);
            }
        } catch (PsError $e) {
            $this->warnings['shading'] = 'a shading could not be converted: ' . $e->getMessage();

            return null;
        }

        return $this->shadingCache[$sh] = $id;
    }

    /** A grey value as written: unchanged, or through the display curve sRGB(g^gamma). */
    private function gray(float $g): float
    {
        if ($this->gamma === null) {
            return $g;
        }
        $y = max(0.0, min(1.0, $g)) ** $this->gamma;

        return $y <= 0.0031308 ? 12.92 * $y : 1.055 * ($y ** (1 / 2.4)) - 0.055;
    }

    /**
     * Grey for shadings and JPEG images, whose values cannot be rewritten: DeviceGray itself, or with a
     * display curve a Separation over DeviceGray whose tint transform applies the curve.
     */
    private function grayColorSpace(): string
    {
        if ($this->gamma === null) {
            return '/DeviceGray';
        }

        return $this->grayCs ??= '[/Separation /EpskitGray /DeviceGray '
            . $this->sampledFunction(1, '/DeviceGray', 1, fn (array $in): array => [$this->gray((float) $in[0])]) . ' 0 R]';
    }

    /** A PDF function (object reference) or array of functions from PostScript function dictionaries. */
    private function functionObject(mixed $f, int $depth = 0): string
    {
        if ($depth > 16) {
            throw new PsError('limitcheck', 'functions nested too deeply');
        }
        if ($f instanceof PsArray) {
            return '[' . implode(' ', array_map(fn ($x) => $this->functionObject($x, $depth + 1), $f->items())) . ']';
        }
        if (!$f instanceof PsDict) {
            throw new PsError('typecheck', 'Function');
        }
        $type = $f->vals['FunctionType'] ?? null;
        $dict = '/FunctionType ' . (is_int($type) ? $type : 0);
        $keys = match ($type) {
            0 => ['Domain', 'Range', 'Size', 'BitsPerSample', 'Order', 'Encode', 'Decode'],
            2 => ['Domain', 'Range', 'C0', 'C1', 'N'],
            3 => ['Domain', 'Range', 'Bounds', 'Encode'],
            default => throw new PsError('rangecheck', 'FunctionType ' . (is_int($type) ? $type : '?')),
        };
        foreach ($keys as $k) {
            if (isset($f->vals[$k])) {
                $dict .= ' /' . $k . ' ' . self::value($f->vals[$k]);
            }
        }
        if ($type === 3) {
            $dict .= ' /Functions ' . $this->functionObject($f->vals['Functions'] ?? throw new PsError('undefined', 'Functions'), $depth + 1);
        }
        if ($type !== 0) {
            return $this->w->add('<< ' . $dict . ' >>') . ' 0 R';
        }
        // Sampled function: the samples come from DataSource (a string or a file).
        $size = $f->vals['Size'] ?? null;
        $range = $f->vals['Range'] ?? null;
        $bps = $f->vals['BitsPerSample'] ?? null;
        if (!$size instanceof PsArray || !$range instanceof PsArray || !is_int($bps)) {
            throw new PsError('rangecheck', 'sampled function');
        }
        $count = (int) array_product(array_map('intval', $size->items())) * intdiv($range->len, 2);
        $need = intdiv($count * $bps + 7, 8);
        $src = $f->vals['DataSource'] ?? null;
        $data = match (true) {
            $src instanceof PsString => $src->value(),
            $src instanceof \Epskit\PostScript\PsFile => $src->read($need),
            default => throw new PsError('typecheck', 'DataSource'),
        };

        return $this->w->addStream(str_pad(substr($data, 0, $need), $need, "\0"), $dict) . ' 0 R';
    }

    /**
     * The stream data (and extra dictionary entries) of a mesh shading (types 4–7). String and file data
     * sources are copied; an array of numbers is packed with 32-bit coordinates and 16-bit color values.
     *
     * @return array{string, string}
     */
    private function meshData(PsDict $sh, int $type, int $nComp): array
    {
        $src = $sh->vals['DataSource'] ?? throw new PsError('undefined', 'DataSource');
        if ($src instanceof PsString) {
            return ['', $src->value()];
        }
        if ($src instanceof \Epskit\PostScript\PsFile) {
            $src->ensure();

            return ['', (string) substr($src->data, $src->pos)];
        }
        if (!$src instanceof PsArray) {
            throw new PsError('typecheck', 'DataSource');
        }
        $vals = array_map('floatval', $src->items());
        // Split the array into records: [flag?, coordinates…, colors…].
        $records = [];
        $i = 0;
        $n = count($vals);
        while ($i < $n) {
            $flag = 0;
            if ($type !== 5) {
                $flag = (int) $vals[$i++];
            }
            [$points, $colors] = match ($type) {
                4, 5 => [1, 1],
                6 => $flag === 0 ? [12, 4] : [8, 2],
                7 => $flag === 0 ? [16, 4] : [12, 2],
            };
            $coords = array_slice($vals, $i, 2 * $points);
            $i += 2 * $points;
            $cols = array_slice($vals, $i, $colors * $nComp);
            $i += $colors * $nComp;
            if (count($coords) < 2 * $points || count($cols) < $colors * $nComp) {
                break;
            }
            $records[] = [$flag, $coords, $cols];
        }
        $xs = $ys = [];
        $cmin = array_fill(0, $nComp, INF);
        $cmax = array_fill(0, $nComp, -INF);
        foreach ($records as [, $coords, $cols]) {
            foreach ($coords as $k => $v) {
                $k % 2 === 0 ? $xs[] = $v : $ys[] = $v;
            }
            foreach ($cols as $k => $v) {
                $c = $k % $nComp;
                $cmin[$c] = min($cmin[$c], $v);
                $cmax[$c] = max($cmax[$c], $v);
            }
        }
        if ($records === []) {
            return [' /BitsPerCoordinate 32 /BitsPerComponent 16' . ($type !== 5 ? ' /BitsPerFlag 8' : ''), ''];
        }
        $xr = [min($xs), max(max($xs), min($xs) + 1e-6)];
        $yr = [min($ys), max(max($ys), min($ys) + 1e-6)];
        $decode = [$xr[0], $xr[1], $yr[0], $yr[1]];
        for ($c = 0; $c < $nComp; $c++) {
            $decode[] = $cmin[$c];
            $decode[] = max($cmax[$c], $cmin[$c] + 1e-6);
        }
        $data = '';
        foreach ($records as [$flag, $coords, $cols]) {
            if ($type !== 5) {
                $data .= chr($flag & 0xFF);
            }
            foreach ($coords as $k => $v) {
                [$lo, $hi] = $k % 2 === 0 ? $xr : $yr;
                $data .= pack('N', (int) round(($v - $lo) / ($hi - $lo) * 4294967295.0));
            }
            foreach ($cols as $k => $v) {
                $c = $k % $nComp;
                $data .= pack('n', (int) round(($v - $decode[4 + 2 * $c]) / ($decode[5 + 2 * $c] - $decode[4 + 2 * $c]) * 65535.0));
            }
        }
        $extra = ' /Decode [' . implode(' ', array_map(static fn ($v) => PdfWriter::num($v, 6), $decode)) . ']';
        $extra .= ' /BitsPerCoordinate 32 /BitsPerComponent 16' . ($type !== 5 ? ' /BitsPerFlag 8' : '');
        // these replace any values given in the PostScript dictionary
        $this->warnings['mesh-array'] = 'mesh shading data given as an array was repacked';

        return [$extra, $data];
    }

    /** PDF text of a simple PostScript value (number, boolean, name, string, array). */
    private static function value(mixed $v, int $depth = 0): string
    {
        if ($depth > 16) {
            return 'null'; // arrays nested this deep are not meaningful PDF values
        }

        return match (true) {
            is_int($v), is_float($v) => PdfWriter::num($v, 6),
            is_bool($v) => $v ? 'true' : 'false',
            $v instanceof PsName => PdfWriter::name($v->name),
            $v instanceof PsString => '<' . bin2hex($v->value()) . '>',
            $v instanceof PsArray => '[' . implode(' ', array_map(static fn ($x) => self::value($x, $depth + 1), $v->items())) . ']',
            default => 'null',
        };
    }

    private function vm(): Interpreter
    {
        return $this->vm ?? throw new \LogicException('PdfDevice::attach() was not called');
    }

    private static function matrix(array $m): string
    {
        return implode(' ', array_map(static fn ($v) => PdfWriter::num($v, 6), $m));
    }

    /** @param list<array> $path */
    private static function pathOps(array $path): string
    {
        $out = '';
        foreach ($path as $seg) {
            switch ($seg[0]) {
                case 'm':
                    $out .= PdfWriter::num($seg[1]) . ' ' . PdfWriter::num($seg[2]) . " m\n";
                    break;
                case 'l':
                    $out .= PdfWriter::num($seg[1]) . ' ' . PdfWriter::num($seg[2]) . " l\n";
                    break;
                case 'c':
                    $out .= PdfWriter::num($seg[1]) . ' ' . PdfWriter::num($seg[2]) . ' ' . PdfWriter::num($seg[3]) . ' '
                        . PdfWriter::num($seg[4]) . ' ' . PdfWriter::num($seg[5]) . ' ' . PdfWriter::num($seg[6]) . " c\n";
                    break;
                case 'h':
                    $out .= "h\n";
                    break;
            }
        }

        return $out;
    }
}
