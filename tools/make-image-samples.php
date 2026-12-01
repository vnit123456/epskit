<?php

declare(strict_types=1);

/**
 * Writes the self-made image and gradient test files (tests/Fixtures) to a folder, so they can be compared
 * with a reference renderer by tools/compare-pdf.php.
 *
 *   php tools/make-image-samples.php [out-dir]
 */

use Epskit\Tests\Fixtures;

require __DIR__ . '/../tests/bootstrap.php';
require_once __DIR__ . '/../tests/Fixtures.php';

$dir = $argv[1] ?? __DIR__ . '/../local/image-samples';
@mkdir($dir, 0777, true);
foreach (Fixtures::imageSamples() + Fixtures::gradientSamples() as $name => $eps) {
    file_put_contents("$dir/$name.eps", $eps);
    echo "$dir/$name.eps\n";
}
