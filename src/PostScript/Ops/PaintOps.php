<?php

declare(strict_types=1);

namespace Epskit\PostScript\Ops;

use Epskit\PostScript\Access;
use Epskit\PostScript\ImageSamples;
use Epskit\PostScript\Interpreter;
use Epskit\PostScript\PsArray;
use Epskit\PostScript\PsDict;
use Epskit\PostScript\PsError;
use Epskit\PostScript\PsFile;
use Epskit\PostScript\PsName;
use Epskit\PostScript\PsString;

/**
 * Painting operators (PLRM 4.4–4.10): they hand the current path, image data or shading to the Device.
 * Image operators always consume their data, so the rest of the program reads from the right place.
 */
final class PaintOps
{
    public static function install(Interpreter $vm): void
    {
        $vm->op('fill', static function () use ($vm): void {
            $vm->device->fill($vm->gs, false);
            PathOps::newPath($vm);
        });
        $vm->op('eofill', static function () use ($vm): void {
            $vm->device->fill($vm->gs, true);
            PathOps::newPath($vm);
        });
        $vm->op('stroke', static function () use ($vm): void {
            $vm->device->stroke($vm->gs);
            PathOps::newPath($vm);
        });
        $vm->op('rectfill', static function () use ($vm): void {
            self::withRects($vm, static fn () => $vm->device->fill($vm->gs, false));
        });
        $vm->op('rectstroke', static function () use ($vm): void {
            $m = $vm->peek() instanceof PsArray && $vm->peek()->len === 6 && $vm->peek(1) instanceof PsArray ? $vm->popMatrix() : null;
            self::withRects($vm, static function () use ($vm, $m): void {
                if ($m !== null) {
                    $vm->gs->ctm = GraphicsOps::multiply($m, $vm->gs->ctm);
                }
                $vm->device->stroke($vm->gs);
            });
        });
        $vm->op('erasepage', static function (): void {
        });
        $vm->op('shfill', static function () use ($vm): void {
            $vm->device->shading($vm->gs, $vm->popDict());
        });
        foreach (['infill', 'ineofill', 'instroke', 'inufill', 'inueofill', 'inustroke'] as $name) {
            $vm->op($name, static function () use ($vm, $name): void {
                // operands: x y, or a user path / aperture; answer "outside"
                $top = $vm->pop();
                if (!$top instanceof PsArray && !in_array($name, ['inufill', 'inueofill', 'inustroke'], true)) {
                    $vm->pop();
                }
                if (in_array($name, ['inufill', 'inueofill', 'inustroke'], true)) {
                    $vm->pop();
                }
                $vm->push(false);
            });
        }

        $vm->op('image', static function () use ($vm): void {
            $top = $vm->peek();
            if ($top instanceof PsDict) {
                self::imageDict($vm, $vm->popDict(), false);

                return;
            }
            $src = $vm->pop();
            $matrix = $vm->popMatrix();
            $bpc = $vm->popInt();
            $h = $vm->popInt();
            $w = $vm->popInt();
            self::paintImage($vm, $w, $h, $bpc, 1, $matrix, [$src], false, false, null, PsName::lit('DeviceGray'));
        });
        $vm->op('colorimage', static function () use ($vm): void {
            $ncomp = $vm->popInt();
            $multi = $vm->popBool();
            if (!in_array($ncomp, [1, 3, 4], true)) {
                throw new PsError('rangecheck');
            }
            $sources = [];
            for ($i = 0; $i < ($multi ? $ncomp : 1); $i++) {
                array_unshift($sources, $vm->pop());
            }
            $matrix = $vm->popMatrix();
            $bpc = $vm->popInt();
            $h = $vm->popInt();
            $w = $vm->popInt();
            $cs = PsName::lit([1 => 'DeviceGray', 3 => 'DeviceRGB', 4 => 'DeviceCMYK'][$ncomp]);
            self::paintImage($vm, $w, $h, $bpc, $ncomp, $matrix, $sources, $multi, false, null, $cs);
        });
        $vm->op('imagemask', static function () use ($vm): void {
            if ($vm->peek() instanceof PsDict) {
                self::imageDict($vm, $vm->popDict(), true);

                return;
            }
            $src = $vm->pop();
            $matrix = $vm->popMatrix();
            $polarity = $vm->popBool();
            $h = $vm->popInt();
            $w = $vm->popInt();
            self::paintImage($vm, $w, $h, 1, 1, $matrix, [$src], false, true, $polarity ? [1.0, 0.0] : [0.0, 1.0], null);
        });

        $vm->op('execform', static function () use ($vm): void {
            $form = $vm->popDict();
            $paint = $form->vals['PaintProc'] ?? throw new PsError('undefined', 'PaintProc');
            $saved = $vm->gs;
            $vm->gs = $saved->copy();
            try {
                $m = $form->vals['Matrix'] ?? null;
                if ($m instanceof PsArray) {
                    $vm->gs->ctm = GraphicsOps::multiply($vm->matrixValues($m), $vm->gs->ctm);
                }
                $bbox = $form->vals['BBox'] ?? null;
                if ($bbox instanceof PsArray && $bbox->len === 4) {
                    [$x0, $y0, $x1, $y1] = array_map('floatval', $bbox->items());
                    PathOps::newPath($vm);
                    $vm->push($vm->newArray([$x0, $y0, $x1 - $x0, $y1 - $y0]));
                    PathOps::appendRects($vm);
                    $vm->gs->clip[] = [$vm->gs->path, false];
                    PathOps::newPath($vm);
                }
                $vm->push($form);
                $vm->callProc($paint);
            } finally {
                $vm->gs = $saved;
            }
        });
        $vm->op('makepattern', static function () use ($vm): void {
            $matrix = $vm->popMatrix();
            $pattern = $vm->popDict();
            if (!is_int($pattern->vals['PatternType'] ?? null)) {
                throw new PsError('rangecheck');
            }
            $copy = $vm->newDict(count($pattern->vals) + 1);
            $copy->vals = $pattern->vals;
            $copy->keyObjs = $pattern->keyObjs;
            $copy->vals['Implementation'] = $vm->newArray(array_map('floatval', GraphicsOps::multiply($matrix, $vm->gs->ctm)));
            $copy->access = Access::READ_ONLY;
            $vm->push($copy);
        });
        $vm->op('setpattern', static function () use ($vm): void {
            $pattern = $vm->peek();
            if (!$pattern instanceof PsDict) {
                throw new PsError('typecheck');
            }
            if ($vm->gs->family !== 'Pattern') {
                // An uncolored pattern (PaintType 2) is painted in the current color space; its components
                // were pushed before the pattern and are consumed by setcolor.
                $uncolored = ($pattern->vals['PaintType'] ?? 1) === 2;
                $space = $uncolored ? $vm->newArray([PsName::lit('Pattern'), $vm->gs->colorSpace]) : PsName::lit('Pattern');
                GraphicsOps::setColorSpace($vm, $space);
            }
            $vm->execValue($vm->systemdict->vals['setcolor']);
        });
    }

    /** Runs a painting procedure on rectangles without disturbing the current path. */
    private static function withRects(Interpreter $vm, \Closure $paint): void
    {
        $saved = $vm->gs;
        $vm->gs = $saved->copy();
        try {
            PathOps::newPath($vm);
            PathOps::appendRects($vm);
            $paint();
        } finally {
            $vm->gs = $saved;
        }
    }

    /** ImageType 1, 3 and 4 dictionaries for image and imagemask (PLRM 4.10.5–4.10.6). */
    private static function imageDict(Interpreter $vm, PsDict $d, bool $mask): void
    {
        $type = $d->vals['ImageType'] ?? 1;
        if ($type === 3) {
            $data = $d->vals['DataDict'] ?? null;
            $maskDict = $d->vals['MaskDict'] ?? null;
            if (!$data instanceof PsDict || !$maskDict instanceof PsDict) {
                throw new PsError('typecheck');
            }
            $interleave = $d->vals['InterleaveType'] ?? 1;
            if ($interleave !== 3) {
                // Mask samples interleaved with the image data: read the data as one block and paint it unmasked.
                $vm->warnings['imagetype3'] = 'masked images with InterleaveType ' . (is_int($interleave) ? $interleave : '?') . ' are painted without their mask';
                self::imageDict($vm, self::withType($vm, $data, 1), false);

                return;
            }
            // Separate sources: the mask is read first, then the image is painted through it.
            $stencil = self::readImage($vm, $maskDict, true);
            $image = self::readImage($vm, $data, false);
            if ($stencil !== null && $image !== null) {
                $image['stencil'] = $stencil;
                $vm->device->image($vm->gs, $image);
            }

            return;
        }
        if ($type !== 1 && $type !== 4) {
            throw new PsError('rangecheck', 'ImageType ' . (is_int($type) ? $type : '?'));
        }
        $image = self::readImage($vm, $d, $mask);
        if ($image === null) {
            return;
        }
        if ($type === 4) {
            $mc = $d->vals['MaskColor'] ?? null;
            if ($mc instanceof PsArray) {
                $image['maskColor'] = array_map('intval', $mc->items());
            }
        }
        $vm->device->image($vm->gs, $image);
    }

    private static function withType(Interpreter $vm, PsDict $d, int $type): PsDict
    {
        $c = $vm->newDict(count($d->vals) + 1);
        $c->vals = $d->vals;
        $c->vals['ImageType'] = $type;

        return $c;
    }

    /**
     * Reads an image dictionary's data. Returns null for an empty image.
     *
     * @return array<string, mixed>|null
     */
    private static function readImage(Interpreter $vm, PsDict $d, bool $mask): ?array
    {
        $get = static fn (string $k) => $d->vals[$k] ?? throw new PsError('undefined', $k);
        $w = $get('Width');
        $h = $get('Height');
        $bpc = $mask ? 1 : $get('BitsPerComponent');
        $matrix = $vm->matrixValues($get('ImageMatrix'));
        $src = $get('DataSource');
        if (!is_int($w) || !is_int($h) || !is_int($bpc)) {
            throw new PsError('typecheck');
        }
        $ncomp = $mask ? 1 : GraphicsOps::componentCount($vm->gs->colorSpace);
        $multi = (bool) ($d->vals['MultipleDataSources'] ?? false);
        $sources = $multi && $src instanceof PsArray && !$src->exec ? $src->items() : [$src];
        $decode = $d->vals['Decode'] ?? null;
        $decodeVals = $decode instanceof PsArray ? array_map('floatval', $decode->items()) : null;
        if ($mask && $decodeVals === null) {
            $decodeVals = [0.0, 1.0];
        }

        return self::read($vm, $w, $h, $bpc, $ncomp, $matrix, $sources, $multi, $mask, $decodeVals, $mask ? null : $vm->gs->colorSpace);
    }

    /**
     * Reads the image data from its source(s) and gives the image to the device.
     *
     * @param list<mixed> $sources
     * @param list<float>|null $decode
     */
    private static function paintImage(Interpreter $vm, int $w, int $h, int $bpc, int $ncomp, array $matrix, array $sources, bool $multi, bool $mask, ?array $decode, mixed $colorSpace): void
    {
        $image = self::read($vm, $w, $h, $bpc, $ncomp, $matrix, $sources, $multi, $mask, $decode, $colorSpace);
        if ($image !== null) {
            $vm->device->image($vm->gs, $image);
        }
    }

    /**
     * The device's image description: samples are returned interleaved (one string) with rows padded to
     * whole bytes, or as the raw JPEG stream for DCTDecode sources.
     *
     * @param list<mixed> $sources
     * @param list<float>|null $decode
     * @return array<string, mixed>|null
     */
    private static function read(Interpreter $vm, int $w, int $h, int $bpc, int $ncomp, array $matrix, array $sources, bool $multi, bool $mask, ?array $decode, mixed $colorSpace): ?array
    {
        if ($w < 0 || $h < 0 || !in_array($bpc, [1, 2, 4, 8, 12, 16], true)) {
            throw new PsError('rangecheck');
        }
        if ($w === 0 || $h === 0) {
            return null;
        }
        if ($w * $h > 400_000_000) {
            throw new PsError('limitcheck');
        }
        $image = [
            'width' => $w, 'height' => $h, 'bitsPerComponent' => $bpc, 'components' => $ncomp, 'matrix' => $matrix,
            'decode' => $decode, 'mask' => $mask, 'data' => null, 'jpeg' => null, 'colorSpace' => $colorSpace,
        ];
        if (count($sources) === 1 && $sources[0] instanceof PsFile && $sources[0]->name === 'DCTDecode') {
            // the JPEG data is passed on as it is (the renderer decodes it): only its own size counts
            $sources[0]->ensure();
            $image['jpeg'] = $sources[0]->jpeg;

            return $image;
        }
        // the samples (and their copy for the device) must fit in the memory left
        if (2 * intdiv($w * $ncomp * $bpc + 7, 8) * $h > \Epskit\PostScript\Filters::outputBudget($vm)) {
            throw new PsError('limitcheck', sprintf('image of %d × %d samples larger than the memory left', $w, $h));
        }
        if ($multi && count($sources) > 1) {
            $planes = self::readData($vm, $sources, intdiv($w * $bpc + 7, 8) * $h);
            $image['data'] = ImageSamples::interleave($planes, $w, $h, $bpc);
        } else {
            $image['data'] = self::readData($vm, [$sources[0]], intdiv($w * $ncomp * $bpc + 7, 8) * $h)[0];
        }

        return $image;
    }

    /**
     * Reads $need bytes from each source. Procedures are called in turn (one call per source per round),
     * as PostScript does, so interleaved reads from the same file stay in order.
     *
     * @param list<mixed> $sources
     * @return list<string>
     */
    private static function readData(Interpreter $vm, array $sources, int $need): array
    {
        $bufs = array_fill(0, count($sources), '');
        $done = array_fill(0, count($sources), false);
        $rounds = 0;
        while (true) {
            $progress = false;
            foreach ($sources as $i => $src) {
                if ($done[$i] || strlen($bufs[$i]) >= $need) {
                    continue;
                }
                $progress = true;
                if ($src instanceof PsString) {
                    if ($src->len === 0) {
                        $done[$i] = true;
                        continue;
                    }
                    $bufs[$i] = substr(str_repeat($src->value(), intdiv($need, $src->len) + 1), 0, $need);
                } elseif ($src instanceof PsFile) {
                    $chunk = $src->read($need - strlen($bufs[$i]));
                    $bufs[$i] .= $chunk;
                    $done[$i] = true;
                } elseif ($src instanceof PsArray) {
                    $vm->callProc($src);
                    $s = $vm->pop();
                    if (!$s instanceof PsString) {
                        throw new PsError('typecheck');
                    }
                    if ($s->len === 0) {
                        $done[$i] = true;
                    } else {
                        $bufs[$i] .= $s->value();
                    }
                } else {
                    throw new PsError('typecheck');
                }
            }
            if (!$progress || ++$rounds > 50_000_000) {
                break;
            }
        }
        foreach ($bufs as $i => $b) {
            $bufs[$i] = str_pad(substr($b, 0, $need), $need, "\0");
        }

        return $bufs;
    }
}
