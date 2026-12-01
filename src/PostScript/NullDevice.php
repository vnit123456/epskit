<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * A device that only counts painting operations (used before the PDF writer exists, and in tests).
 */
final class NullDevice implements Device
{
    /** @var array<string, int> */
    public array $counts = ['fill' => 0, 'stroke' => 0, 'image' => 0, 'shading' => 0, 'page' => 0];

    public function fill(GraphicsState $gs, bool $evenOdd): void
    {
        $this->counts['fill']++;
    }

    public function stroke(GraphicsState $gs): void
    {
        $this->counts['stroke']++;
    }

    public function image(GraphicsState $gs, array $image): void
    {
        $this->counts['image']++;
    }

    public function shading(GraphicsState $gs, PsDict $shading): void
    {
        $this->counts['shading']++;
    }

    public function showPage(): void
    {
        $this->counts['page']++;
    }
}
