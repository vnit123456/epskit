<?php

declare(strict_types=1);

/**
 * Builds the resources/ folder bundled with epskit from a checkout of Adobe's CMap resources
 * (https://github.com/adobe-type-tools/cmap-resources, BSD-3-Clause):
 *
 *  - resources/cmap/<name>.gz: the CMaps of Adobe-Japan1 and Adobe-Identity-0, gzip-compressed;
 *  - resources/cid2unicode/Adobe-Japan1.bin.gz: CID → Unicode from Adobe-Japan1's cid2code.txt, as
 *    "CIDU", the CID count and one 32-bit code point per CID (big-endian; 0: none), gzip-compressed;
 *  - resources/LICENSE-cmap-resources.md: the license of the source files.
 *
 *   php tools/build-resources.php [path/to/cmap-resources]
 */

use Epskit\PostScript\Fonts\CidSubstitute;

require __DIR__ . '/../tests/bootstrap.php';

$src = rtrim($argv[1] ?? __DIR__ . '/../../epskit-resources/cmap-resources', '/\\');
$out = __DIR__ . '/../resources';
if (!is_file("$src/LICENSE.md") || !is_dir("$src/Adobe-Japan1-7/CMap")) {
    fwrite(STDERR, "not a cmap-resources checkout with Adobe-Japan1-7: $src\n");
    exit(1);
}
@mkdir("$out/cmap", 0777, true);
@mkdir("$out/cid2unicode", 0777, true);

$count = 0;
$bytes = 0;
foreach (['Adobe-Japan1-7', 'Adobe-Identity-0'] as $collection) {
    foreach (glob("$src/$collection/CMap/*") ?: [] as $file) {
        $name = basename($file);
        if (!is_file($file) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]*$/D', $name) !== 1) {
            continue;
        }
        $gz = gzencode((string) file_get_contents($file), 9);
        file_put_contents("$out/cmap/$name.gz", $gz);
        $count++;
        $bytes += strlen($gz);
    }
}

$map = CidSubstitute::readCid2Code("$src/Adobe-Japan1-7/cid2code.txt");
$n = max(array_keys($map)) + 1;
$table = 'CIDU' . pack('N', $n);
for ($cid = 0; $cid < $n; $cid++) {
    $table .= pack('N', $map[$cid] ?? 0);
}
file_put_contents("$out/cid2unicode/Adobe-Japan1.bin.gz", gzencode($table, 9));
copy("$src/LICENSE.md", "$out/LICENSE-cmap-resources.md");

printf("%d CMaps (%d KB), CID → Unicode for %d CIDs (%d KB)\n", $count, intdiv($bytes, 1024), count($map),
    intdiv((int) filesize("$out/cid2unicode/Adobe-Japan1.bin.gz"), 1024));
