# epskit

PHP toolkit for EPS (Encapsulated PostScript-compatible), PDF and Illustrator files, without Ghostscript:
preview extraction and EPS → PDF conversion in pure PHP, and thumbnails of EPS / PDF / .ai files rendered
with [PDFium](https://pdfium.googlesource.com/pdfium/).

## Usage

### Create the converter

```php
$epskit = new Epskit\Epskit();
```

### Thumbnail of an .eps, .ai or .pdf file

The image is written to the output file; its extension (`.png`, `.jpg`) chooses the format. By default
the resolution is 160 dpi, so the image has the artwork's own size.

```php
$epskit->convertThumbnail('artwork.eps', 'artwork.png');
```

### Thumbnail that fits in a box

The image is made smaller to fit in 200 × 200 px (aspect ratio kept, never enlarged).

```php
$epskit->convertThumbnail('artwork.ai', 'artwork_s.jpg', maxWidth: 200, maxHeight: 200);
```

### Thumbnail in memory

Without an output file, the image stays in memory.

```php
$thumb = $epskit->convertThumbnail('artwork.pdf');

echo $thumb->width . ' x ' . $thumb->height;
$png = $thumb->image; // PNG bytes
```

### EPS → PDF

```php
$result = $epskit->convertPdf('artwork.eps', 'artwork.pdf');

foreach ($result->warnings as $warning) {
    echo $warning, "\n"; // e.g. a font that was substituted
}
```

### Errors

Only `.eps`, `.ai` and `.pdf` files are accepted; any other file, or a file whose contents do not match
its extension, raises an `Epskit\EpskitException`:

```php
try {
    $epskit->convertThumbnail($input, $output);
} catch (Epskit\EpskitException $e) {
    echo 'Cannot make a thumbnail: ' . $e->getMessage();
}
```

### Options of `convertThumbnail()`

| Option | Default | Meaning |
|---|---|---|
| `dpi` | 160 | Resolution; the image has the artwork's size at this resolution |
| `maxWidth`, `maxHeight` | none | If the image would be larger, it is made smaller to fit (aspect ratio kept, never enlarged) |
| `format` | from the output file name, else PNG | `png` or `jpeg` |
| `quality` | 90 | JPEG quality |
| `page` | 1 | Page of a PDF |

### Command line

```
vendor/bin/epskit thumbnail artwork.ai artwork.png --dpi=160 --max-width=400 --max-height=400
```

## Status

Early development, used internally. EPS → PDF conversion writes paths, fills, strokes, clipping, colors
(spot colors kept), images, smooth shadings, patterns and text in embedded Type 1 / Type 3 / CID-keyed
fonts (e.g. Japanese fonts embedded by Illustrator). Fonts that are not embedded are drawn with
substitute fonts found on the computer (see *Fonts that are not embedded*).

## Requirements

- PHP 8.1 or later with `ext-zlib` and `ext-gd`.
- `ext-ffi` enabled (`ffi.enable=true`) for fast thumbnails — recommended, see *Enable FFI on the server*.

## Installation

```
composer require epskit/epskit
```

(The package is not published yet; use a path repository in the meantime.)

### Enable FFI on the server (recommended)

Thumbnails work without any configuration, but then each one takes about 2–3 s (the bundled `pdfium-cli`
program is started every time). With PHP's FFI extension enabled, PDFium runs inside PHP: about
20–700 ms per thumbnail. Composer cannot change php.ini, so do this once on each server:

```ini
; php.ini used by the web server (Apache, PHP-FPM) and by the command line
extension=ffi
ffi.enable=true
```

- **Windows**: `php_ffi.dll` ships with PHP in the `ext` folder; remove the `;` in front of
  `extension=ffi`, and change `ffi.enable` from its default `preload` (which only works on the command
  line) to `true`.
- **Linux**: FFI is part of the usual PHP packages (e.g. Ubuntu `php8.x-cli` / `php8.x-fpm`); set
  `ffi.enable=true` in the php.ini of the web server (e.g. `/etc/php/8.x/apache2/php.ini` or
  `/etc/php/8.x/fpm/php.ini`).
- Restart the web server, then check: `php -r "var_dump(extension_loaded('ffi'), ini_get('ffi.enable'));"`
  on the command line, and the *FFI* section of `phpinfo()` for the web server.

`ffi.enable=true` lets PHP code on that server load native libraries; keep it to servers whose PHP code
you control.

## How thumbnails are made

PDF files and Illustrator 9+ files (which are PDF files) are rendered by
[PDFium](https://pdfium.googlesource.com/pdfium/); EPS files and Illustrator 3–8 files (PostScript) are
first converted to PDF by `Epskit\EpsToPdf`, then rendered. The image covers the page (PDF) or the
bounding box (EPS), on white.

PDFium is bundled for Windows x64 and Linux x64 in `resources/pdfium/` (nothing else to install): the
PDFium library and the `pdfium-cli` program ([klippa-app/pdfium-cli](https://github.com/klippa-app/pdfium-cli),
PDFium built as WebAssembly in one executable). epskit uses the library through PHP's FFI extension when it
is enabled (`extension=ffi` and `ffi.enable=true` in php.ini; fast, in-process), and otherwise runs the
program (no php.ini change; about 2–3 s per image). With FFI a size limit is applied while rendering;
with the program the image is scaled down with GD. Other platforms, or another PDFium, can be used with
the `EPSKIT_PDFIUM` environment variable or `new Epskit\Epskit(Epskit\Render\Pdfium::renderer('/path'))`.
Files are passed in memory, so file names in any language work.

The lower-level classes behind `Epskit` are `Epskit\Thumbnailer`, `Epskit\EpsToPdf` and
`Epskit\Render\Pdfium`.

## Previews stored in EPS files

Many EPS files carry a preview image that can be read without interpreting any PostScript:

```php
$eps = Epskit\EpsFile::fromFile('artwork.eps');
$best = (new Epskit\PreviewExtractor())->extract($eps)->best(200);   // long side >= 200 px, or null
if ($best !== null) {
    file_put_contents('preview.png', $best->toPng());
}
echo $eps->dsc()->creator();            // DSC header comments, e.g. the application
print_r($eps->boundingBox());           // [llx, lly, urx, ury] in points
```

| Source | Typical producer | Notes |
|---|---|---|
| Full raster image (`%ImageData`) | Photoshop EPS | Original pixels: grayscale, bitmap, duotone, RGB, CMYK, Lab; JPEG, hex, ASCII85 or binary encoding |
| XMP thumbnail (`xmpGImg`) | Illustrator CS5 and later, other Adobe apps | JPEG, long side up to 256 px |
| TIFF preview in the DOS EPS header | Most Windows / cross-platform EPS writers | Uncompressed, LZW, PackBits; 1–16 bit; gray, RGB, palette, CMYK, alpha |
| Photoshop thumbnail resource (8BIM 1036/1033) | Photoshop EPS | JPEG, up to 160 px |
| EPSI preview (`%%BeginPreview`) | Various | 1–8 bit grayscale |
| WMF preview in the DOS EPS header | Some Windows apps | Listed only (not decoded) |

Command line: `vendor/bin/epskit info|preview|extract artwork.eps …` (run `vendor/bin/epskit` for help).

## Fonts that are not embedded

EPS files often name fonts without embedding them: Japanese fonts such as `KozGoPr6N-Regular-90ms-RKSJ-H`
(a CIDFont plus a CMap) or base fonts such as `Arial-BoldMT`. `EpsToPdf` draws such text with substitute
fonts, with nothing to configure:

- the CMaps it needs (Adobe-Japan1 and Identity, from Adobe's
  [cmap-resources](https://github.com/adobe-type-tools/cmap-resources), BSD-3-Clause) and a CID → Unicode
  table are bundled in `resources/`;
- glyphs come from the fonts of the operating system: Yu Gothic or MS Gothic, Arial, Times New Roman and
  Courier New on Windows; Noto Sans CJK and Liberation on Linux; Hiragino and Arial on macOS. A font
  placed in `resources/fonts/` (OpenType or TrueType, e.g. Noto Sans CJK JP) is used before the system's
  Japanese font.

OpenType (CFF) and TrueType fonts, including collections (`.ttc`), can be used. Other choices:

```php
use Epskit\PostScript\FontResources;
use Epskit\PostScript\Fonts\CidSubstitute;

$resources = new FontResources(
    cmapDirs: [FontResources::BUNDLED . '/cmap'],
    cidFonts: ['Adobe-Japan1' => new CidSubstitute('/opt/fonts/NotoSansCJKjp-Regular.otf',
        FontResources::BUNDLED . '/cid2unicode/Adobe-Japan1.bin.gz', CidSubstitute::JAPAN1_HALF_WIDTH)],
    fonts: ['Arial-BoldMT' => '/opt/fonts/arialbd.ttf'],
    families: FontResources::systemFamilies(),         // sans / serif / mono for other base fonts
);
$result = (new Epskit\EpsToPdf(fontResources: $resources))->convert($eps);
$result = (new Epskit\EpsToPdf(fontResources: new FontResources()))->convert($eps); // no substitutes
```

With `Epskit`, pass them as `new Epskit\Epskit(fonts: $resources)`. A substitute keeps the text and its
layout but not the original typeface; each one is listed in the warnings.

## PostScript interpreter (in progress)

`Epskit\PostScript\Interpreter` is a LanguageLevel 3 interpreter written from the PostScript Language
Reference: scanner, execution loop, error handling (`errordict`, `stopped`), save/restore, about 300
operators, filters (ASCIIHex, ASCII85, RunLength, LZW, Flate, SubFile, ReusableStream; DCT is delimited and
passed through), `eexec`, resources and CMaps, graphics state, paths, colors, Type 1 charstrings, Type 3
fonts, CID-keyed fonts (CMaps, CIDFontType 0, horizontal and vertical writing) and, for substitute fonts,
OpenType CFF outlines (Type 2 charstrings). Painting operations go to a `Device`; `Epskit\Pdf\PdfDevice` writes them as one PDF page.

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

`tools/build-resources.php path/to/cmap-resources` regenerates `resources/` from Adobe's CMap resources.

## Clean-room statement

epskit is written from public specifications only: Adobe's *PostScript Language Reference* (3rd ed.),
*Encapsulated PostScript File Format Specification* 3.0, *Document Structuring Conventions*
Specification 3.0, Adobe technical notes 5014 (CID-keyed fonts), 5176 (CFF) and 5177 (Type 2
charstrings), the OpenType, TIFF 6.0 and XMP specifications. It contains no code derived
from Ghostscript or other PostScript interpreters, and no Adobe fonts or procedure sets. The PDFium
builds and the CMap data in `resources/` are third-party components, distributed unchanged under their
own licenses (see [THIRD-PARTY-NOTICES.md](THIRD-PARTY-NOTICES.md)).

PostScript, Photoshop and Illustrator are trademarks of Adobe. epskit is not affiliated with Adobe.

## License

Copyright 2026 Tran Ba Dai.

epskit's own code: Apache License 2.0, see [LICENSE](LICENSE) and [NOTICE](NOTICE). Bundled third-party components (PDFium,
CMap resources) keep their licenses, all permissive: see [THIRD-PARTY-NOTICES.md](THIRD-PARTY-NOTICES.md).
