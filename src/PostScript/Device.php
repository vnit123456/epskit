<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * Receives the painting operations of the interpreter. The PDF writer implements this interface;
 * the interpreter itself never produces pixels.
 */
interface Device
{
    public function fill(GraphicsState $gs, bool $evenOdd): void;

    public function stroke(GraphicsState $gs): void;

    /**
     * @param array<string, mixed> $image width, height, bitsPerComponent, components, matrix, decode,
     *        mask (bool), data (string|null) or jpeg (string|null), colorSpace
     */
    public function image(GraphicsState $gs, array $image): void;

    public function shading(GraphicsState $gs, PsDict $shading): void;

    public function showPage(): void;
}
