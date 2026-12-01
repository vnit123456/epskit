<?php

declare(strict_types=1);

/**
 * Font resources for the development tools: FontResources::default() (the bundled CMaps and tables, a
 * font in resources/fonts/ or the system's fonts), or the folder given with --resources=DIR (Adobe's
 * cmap-resources and fonts/*.otf), or none with --resources=none.
 */

use Epskit\PostScript\FontResources;

function toolFontResources(array $argv): FontResources
{
    foreach ($argv as $arg) {
        if (str_starts_with($arg, '--resources=')) {
            $dir = substr($arg, 12);
            if ($dir === 'none') {
                return new FontResources();
            }

            return FontResources::fromFolder($dir, [
                'Adobe-Japan1' => 'fonts/NotoSansCJKjp-Regular.otf',
                'Adobe-Japan1/serif' => 'fonts/NotoSerifCJKjp-Regular.otf',
            ]);
        }
    }

    return FontResources::default();
}
