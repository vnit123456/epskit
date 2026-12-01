<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * The PostScript graphics state. Paths and the clipping path are kept in device space (points, origin at
 * the lower left), as PostScript requires; segments are ['m', x, y], ['l', x, y],
 * ['c', x1, y1, x2, y2, x3, y3] and ['h'].
 */
final class GraphicsState
{
    /** @var array{float, float, float, float, float, float} */
    public array $ctm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
    /** @var list<array> */
    public array $path = [];
    /** @var array{float, float}|null device coordinates */
    public ?array $point = null;
    /** @var array{float, float}|null start of the current subpath (for closepath) */
    public ?array $subpathStart = null;
    /** @var list<array{list<array>, bool}> clip paths intersected so far (path, even-odd); empty = whole page */
    public array $clip = [];

    /** PostScript object describing the color space: a name or an array. */
    public mixed $colorSpace;
    public string $family = 'DeviceGray';
    /** @var list<float> */
    public array $color = [0.0];
    /** Pattern dictionary when the color space is /Pattern. */
    public ?PsDict $pattern = null;

    public float $lineWidth = 1.0;
    public int $lineCap = 0;
    public int $lineJoin = 0;
    public float $miterLimit = 10.0;
    /** @var list<float> */
    public array $dash = [];
    public float $dashOffset = 0.0;
    public float $flatness = 1.0;
    /** Device default true, as raster devices (and the reference renderer) use. */
    public bool $strokeAdjust = true;
    public bool $overprint = false;
    public float $smoothness = 0.02;
    public ?PsDict $font = null;

    // Device-dependent parameters: stored and returned, not used for output.
    public mixed $halftone = null;
    public mixed $screen = null;        // [frequency, angle, proc]
    public mixed $colorScreen = null;   // 12 values
    public mixed $transfer = null;      // proc
    public mixed $colorTransfer = null; // 4 procs
    public mixed $blackGeneration = null;
    public mixed $undercolorRemoval = null;
    public mixed $colorRendering = null;

    /** True for states pushed by save (grestore does not go below them). */
    public bool $fromSave = false;

    public function __construct()
    {
        $this->colorSpace = PsName::lit('DeviceGray');
    }

    public function copy(): self
    {
        $c = clone $this;
        $c->fromSave = false;

        return $c;
    }
}
