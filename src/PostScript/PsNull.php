<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * The PostScript null object (a singleton, so that PHP null never appears on the stacks).
 */
final class PsNull
{
    private static ?self $instance = null;

    private function __construct()
    {
    }

    public static function get(): self
    {
        return self::$instance ??= new self();
    }
}
