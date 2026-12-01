# epskit

Pure-PHP toolkit for EPS (Encapsulated PostScript-compatible) files, with no Ghostscript and no other
external program.

**Status:** early development. Preview extraction works. EPS → PDF conversion (`Epskit\EpsToPdf`) writes
paths, fills, strokes, clipping, colors (spot colors kept), images, smooth shadings, patterns and text in
embedded Type 1 / Type 3 fonts; fonts that are not embedded (e.g. Japanese CID fonts) are still missing.

## What it does today

`epskit` reads the preview images that applications store inside EPS files, without interpreting any
PostScript code:

| Source | Typical producer | Notes |
|---|---|---|
| Full raster image (`%ImageData`) | Photoshop EPS | Original pixels: grayscale, bitmap, duotone, RGB, CMYK, Lab; JPEG, hex, ASCII85 or binary encoding |
| XMP thumbnail (`xmpGImg`) | Illustrator CS5 and later, other Adobe apps | JPEG, long side up to 256 px |
| TIFF preview in the DOS EPS header | Most Windows / cross-platform EPS writers | Uncompressed, LZW, PackBits; 1–16 bit; gray, RGB, palette, CMYK, alpha |
| Photoshop thumbnail resource (8BIM 1036/1033) | Photoshop EPS | JPEG, up to 160 px |
| EPSI preview (`%%BeginPreview`) | Various | 1–8 bit grayscale |
| WMF preview in the DOS EPS header | Some Windows apps | Listed only (not decoded) |

Previews are returned best first (largest, then by source quality) and can be written as PNG.

## Requirements

- PHP 8.1 or later with `ext-zlib`.
- `ext-gd` to convert JPEG previews to PNG (optional for everything else).

## Installation

```
composer require epskit/epskit
```

(The package is not published yet; use a path repository in the meantime.)

## Usage

```php
use Epskit\EpsFile;
use Epskit\PreviewExtractor;

$eps = EpsFile::fromFile('artwork.eps');
$previews = (new PreviewExtractor())->extract($eps);

$best = $previews->best(200);          // largest preview with a long side >= 200 px, or null
if ($best !== null) {
    file_put_contents('artwork.png', $best->toPng());
    echo $best->source->value, ' ', $best->width, 'x', $best->height, "\n";
}

$eps->dsc()->creator();                // DSC header comments
$eps->boundingBox();                   // [llx, lly, urx, ury] in points

// EPS → PDF (work in progress, see Status)
$result = (new Epskit\EpsToPdf())->convert($eps);
file_put_contents('artwork.pdf', $result->pdf);
$result->complete;                     // false when the program stopped on an error ($result->failure)
$result->warnings;                     // features not converted yet, substituted fonts…
```

Command line:

```
vendor/bin/epskit info artwork.eps
vendor/bin/epskit preview artwork.eps artwork.png --min=200
vendor/bin/epskit extract artwork.eps out/
```

## PostScript interpreter (in progress)

`Epskit\PostScript\Interpreter` is a LanguageLevel 3 interpreter written from the PostScript Language
Reference: scanner, execution loop, error handling (`errordict`, `stopped`), save/restore, about 300
operators, filters (ASCIIHex, ASCII85, RunLength, LZW, Flate, SubFile, ReusableStream; DCT is delimited and
passed through), `eexec`, resources and CMaps, graphics state, paths, colors, Type 1 charstrings and Type 3
fonts. Painting operations go to a `Device`; `Epskit\Pdf\PdfDevice` writes them as one PDF page.

```php
$vm = new Epskit\PostScript\Interpreter();      // NullDevice: counts painting operations
$ok = $vm->run($eps->postScript());               // false: $vm->failure says what stopped it
```

## Safety

EPS files are untrusted input. Preview extraction never executes PostScript, checks every offset and
length, and limits image sizes (`PreviewExtractor` takes a pixel limit, 50 million by default).

The interpreter has no way to reach the host file system (`file`, `run`, `deletefile`, `renamefile` fail
with `invalidfileaccess`; only `%stdout`/`%stderr` exist, captured in memory) and enforces limits on
operations, time, memory, stack depths, string and array sizes (`Epskit\PostScript\Limits`). An internal
defect is reported as a failure instead of escaping to the host.

## Development

```
php tests/run.php
```

The test suite builds all its fixtures in memory; no third-party sample files are stored in this
repository.

`tools/check-samples.php` runs the extractor over a local folder of real files and can compare the
results with a reference renderer. It is a development aid only.

## Clean-room statement

epskit is written from public specifications only: Adobe's *PostScript Language Reference* (3rd ed.),
*Encapsulated PostScript File Format Specification* 3.0, *Document Structuring Conventions*
Specification 3.0, the TIFF 6.0 specification and the XMP specification. It contains no code derived
from Ghostscript or other PostScript interpreters, and no Adobe fonts or procedure sets.

PostScript, Photoshop and Illustrator are trademarks of Adobe. epskit is not affiliated with Adobe.

## License

Apache License 2.0. See [LICENSE](LICENSE).
