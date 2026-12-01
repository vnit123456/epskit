<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * The PostScript mark object (singleton).
 */
final class PsMark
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
