<?php

declare(strict_types=1);

namespace Epskit\PostScript;

use Epskit\PostScript\Fonts\CidSubstitute;

/**
 * Resources the host application provides from its own disk (never paths chosen by the PostScript
 * program): predefined CMaps and substitute fonts for fonts that a file uses without embedding them.
 *
 * FontResources::default() is what EpsToPdf uses unless told otherwise: the CMaps and CID → Unicode
 * tables bundled with epskit (resources/), a font placed in resources/fonts/ if any, else the fonts of the
 * operating system (Windows: Yu Gothic / MS Gothic, Arial, Times New Roman, Courier New; Linux: Noto Sans
 * CJK and Liberation; macOS: Hiragino and Arial…). An explicit configuration:
 *
 *   new FontResources(
 *       cmapDirs: ['/opt/cmap-resources/Adobe-Japan1-7/CMap'],
 *       cidFonts: ['Adobe-Japan1' => new CidSubstitute('/opt/fonts/NotoSansCJKjp-Regular.otf',
 *                                                      '/opt/cmap-resources/Adobe-Japan1-7/cid2code.txt')],
 *       families: ['sans' => ['/opt/fonts/LiberationSans-Regular.ttf', …]],
 *   );
 */
final class FontResources
{
    /** Largest CMap file read (the biggest Adobe CMaps are a few hundred KB). */
    private const MAX_CMAP_BYTES = 4_000_000;
    /** The folder with the CMaps and tables bundled with epskit. */
    public const BUNDLED = __DIR__ . '/../../resources';

    private static ?self $default = null;

    /**
     * @param list<string> $cmapDirs folders of CMap resource files, each file named after its CMap (or
     *        that name plus ".gz")
     * @param array<string, CidSubstitute> $cidFonts substitute fonts keyed by character collection,
     *        "Registry-Ordering" (e.g. "Adobe-Japan1"), or "Registry-Ordering/serif" for the font used
     *        for Mincho / Ming designs; the first one also stands in when the collection is unknown
     * @param array<string, string> $fonts substitute font file for a base font name ("Arial-BoldMT" => file)
     * @param array<string, list<string>> $families substitute font files for other base fonts by design:
     *        "sans", "serif", "mono" => [regular, bold, italic, bold italic] (missing styles use regular)
     */
    public function __construct(
        public readonly array $cmapDirs = [],
        public readonly array $cidFonts = [],
        public readonly array $fonts = [],
        public readonly array $families = [],
    ) {
    }

    /**
     * The bundled CMaps and tables with the fonts found on this computer (cached per process).
     */
    public static function default(): self
    {
        if (self::$default !== null) {
            return self::$default;
        }
        $bundled = realpath(self::BUNDLED) ?: self::BUNDLED;
        $cmapDirs = is_dir($bundled . '/cmap') ? [$bundled . '/cmap'] : [];
        $table = $bundled . '/cid2unicode/Adobe-Japan1.bin.gz';
        $cidFonts = [];
        if (is_file($table)) {
            foreach (self::japaneseFonts($bundled . '/fonts') as $key => [$file, $index]) {
                $cidFonts[$key] = new CidSubstitute($file, $table, CidSubstitute::JAPAN1_HALF_WIDTH, $index);
            }
        }

        return self::$default = new self($cmapDirs, $cidFonts, [], self::systemFamilies());
    }

    /**
     * Resources found in a folder: every folder named "CMap" holds CMap files, and each
     * "<Registry>-<Ordering>-<Supplement>/cid2code.txt" (the layout of Adobe's cmap-resources) gives the
     * CID → Unicode table of a collection; $fonts names the substitute font file of each collection.
     *
     *   FontResources::fromFolder('/opt/epskit-resources', ['Adobe-Japan1' => 'fonts/NotoSansCJKjp-Regular.otf']);
     *
     * @param array<string, string> $fonts collection => font file (absolute, or relative to $dir)
     * @param array<string, list<string>>|null $families Latin substitute fonts (null: the system's)
     */
    public static function fromFolder(string $dir, array $fonts = [], ?array $families = null): self
    {
        if (!is_dir($dir)) {
            throw new \RuntimeException('not a folder: ' . $dir);
        }
        $cmapDirs = [];
        $tables = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        $it->setMaxDepth(4);
        foreach ($it as $f) {
            if ($f->isDir() && $f->getFilename() === 'CMap') {
                $cmapDirs[] = $f->getPathname();
            } elseif ($f->isFile() && $f->getFilename() === 'cid2code.txt') {
                $collection = preg_replace('/-\d+$/', '', basename($f->getPath()));
                $tables[$collection] = $f->getPathname();
            }
        }
        sort($cmapDirs);
        $subs = [];
        foreach ($fonts as $key => $file) {
            $collection = explode('/', $key)[0];
            $path = preg_match('~^(?:[A-Za-z]:)?[/\\\\]~', $file) === 1 ? $file : rtrim($dir, '/\\') . '/' . $file;
            if (isset($tables[$collection]) && is_file($path)) {
                $subs[$key] = new CidSubstitute($path, $tables[$collection],
                    $collection === 'Adobe-Japan1' ? CidSubstitute::JAPAN1_HALF_WIDTH : []);
            }
        }

        return new self($cmapDirs, $subs, [], $families ?? self::systemFamilies());
    }

    /** Source of a predefined CMap, or null. Names are checked so that they cannot leave the folders. */
    public function cmapSource(string $name): ?string
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,127}$/D', $name) !== 1 || str_contains($name, '..')) {
            return null;
        }
        foreach ($this->cmapDirs as $dir) {
            $path = rtrim($dir, '/\\') . '/' . $name;
            if (is_file($path) && filesize($path) <= self::MAX_CMAP_BYTES) {
                $s = file_get_contents($path);
                if ($s !== false) {
                    return $s;
                }
            }
            if (is_file($path . '.gz') && filesize($path . '.gz') <= self::MAX_CMAP_BYTES) {
                $s = @gzdecode((string) file_get_contents($path . '.gz'), self::MAX_CMAP_BYTES);
                if ($s !== false) {
                    return $s;
                }
            }
        }

        return null;
    }

    /**
     * Substitute font for a character collection ("Adobe-Japan1"); the Mincho / Ming one when the missing
     * font's name says so and one is configured. Null for unknown collections.
     */
    public function cidSubstitute(?string $collection, string $fontName = ''): ?CidSubstitute
    {
        if ($this->cidFonts === []) {
            return null;
        }
        $collection ??= (string) array_key_first($this->cidFonts);
        $collection = explode('/', $collection)[0];
        if (preg_match('/Min(?![a-z])|[Mm]incho|Ming(?![a-z])|[Rr]yumin|Song|Batang|Myungjo/', $fontName) === 1 && isset($this->cidFonts[$collection . '/serif'])) {
            return $this->cidFonts[$collection . '/serif'];
        }

        return $this->cidFonts[$collection] ?? null;
    }

    /**
     * Font file for a base font that is not embedded: the configured file for that name, else the
     * family (sans, serif, mono) and style (bold, italic) that the name suggests. Null for symbol fonts.
     */
    public function baseFontFile(string $name): ?string
    {
        if (isset($this->fonts[$name])) {
            return $this->fonts[$name];
        }
        if ($this->families === [] || preg_match('/symbol|dingbat|wingding|webding|zapf/i', $name) === 1) {
            return null;
        }
        $n = strtolower($name);
        $family = match (true) {
            preg_match('/courier|mono|consol|typewriter|ocr/', $n) === 1 => 'mono',
            preg_match('/sans|gothic|arial|helvet|verdana|tahoma|frutiger|univers|futura|gill|myriad|segoe|calibri/', $n) === 1 => 'sans',
            preg_match('/times|roman|serif|garamond|georgia|century|bodoni|minion|palatino|baskerville|caslon|bookman|schoolbook|mincho/', $n) === 1 => 'serif',
            default => 'sans',
        };
        $files = $this->families[$family] ?? $this->families['sans'] ?? reset($this->families);
        $bold = preg_match('/bold|black|heavy|semibold|demi|extrabold|ultra|-b$|-bd|w[6-9]/', $n) === 1;
        $italic = preg_match('/italic|oblique|-it$|-i$|-bi$|-boldit/', $n) === 1;
        $style = ($bold ? 1 : 0) + ($italic ? 2 : 0);

        return $files[$style] ?? $files[$bold ? 1 : 0] ?? $files[0] ?? null;
    }

    /**
     * Latin fonts of the operating system: Arial / Times New Roman / Courier New (Windows, macOS), or
     * Liberation Sans / Serif / Mono (Linux).
     *
     * @return array<string, list<string>>
     */
    public static function systemFamilies(): array
    {
        $win = rtrim((string) (getenv('WINDIR') ?: 'C:/Windows'), '/\\') . '/Fonts/';
        $candidates = [
            'sans' => [[$win, ['arial.ttf', 'arialbd.ttf', 'ariali.ttf', 'arialbi.ttf']],
                ['/usr/share/fonts/truetype/liberation/', ['LiberationSans-Regular.ttf', 'LiberationSans-Bold.ttf', 'LiberationSans-Italic.ttf', 'LiberationSans-BoldItalic.ttf']],
                ['/usr/share/fonts/truetype/liberation2/', ['LiberationSans-Regular.ttf', 'LiberationSans-Bold.ttf', 'LiberationSans-Italic.ttf', 'LiberationSans-BoldItalic.ttf']],
                ['/usr/share/fonts/liberation-sans/', ['LiberationSans-Regular.ttf', 'LiberationSans-Bold.ttf', 'LiberationSans-Italic.ttf', 'LiberationSans-BoldItalic.ttf']],
                ['/System/Library/Fonts/Supplemental/', ['Arial.ttf', 'Arial Bold.ttf', 'Arial Italic.ttf', 'Arial Bold Italic.ttf']]],
            'serif' => [[$win, ['times.ttf', 'timesbd.ttf', 'timesi.ttf', 'timesbi.ttf']],
                ['/usr/share/fonts/truetype/liberation/', ['LiberationSerif-Regular.ttf', 'LiberationSerif-Bold.ttf', 'LiberationSerif-Italic.ttf', 'LiberationSerif-BoldItalic.ttf']],
                ['/usr/share/fonts/truetype/liberation2/', ['LiberationSerif-Regular.ttf', 'LiberationSerif-Bold.ttf', 'LiberationSerif-Italic.ttf', 'LiberationSerif-BoldItalic.ttf']],
                ['/System/Library/Fonts/Supplemental/', ['Times New Roman.ttf', 'Times New Roman Bold.ttf', 'Times New Roman Italic.ttf', 'Times New Roman Bold Italic.ttf']]],
            'mono' => [[$win, ['cour.ttf', 'courbd.ttf', 'couri.ttf', 'courbi.ttf']],
                ['/usr/share/fonts/truetype/liberation/', ['LiberationMono-Regular.ttf', 'LiberationMono-Bold.ttf', 'LiberationMono-Italic.ttf', 'LiberationMono-BoldItalic.ttf']],
                ['/usr/share/fonts/truetype/liberation2/', ['LiberationMono-Regular.ttf', 'LiberationMono-Bold.ttf', 'LiberationMono-Italic.ttf', 'LiberationMono-BoldItalic.ttf']],
                ['/System/Library/Fonts/Supplemental/', ['Courier New.ttf', 'Courier New Bold.ttf', 'Courier New Italic.ttf', 'Courier New Bold Italic.ttf']]],
        ];
        $out = [];
        foreach ($candidates as $family => $sets) {
            foreach ($sets as [$dir, $files]) {
                if (is_file($dir . $files[0])) {
                    $out[$family] = array_map(static fn (string $f): ?string => is_file($dir . $f) ? $dir . $f : null, $files);
                    $out[$family] = array_map(static fn (?string $f): string => $f ?? $dir . $files[0], $out[$family]);
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * Japanese fonts: a font placed in $bundledDir (an .otf/.ttf/.ttc whose name says Mincho/Serif is
     * the serif one), else the system's Gothic and Mincho fonts.
     *
     * @return array<string, array{string, int}> "Adobe-Japan1" (and "Adobe-Japan1/serif") => [file, index]
     */
    private static function japaneseFonts(string $bundledDir): array
    {
        $out = [];
        foreach (is_dir($bundledDir) ? (glob($bundledDir . '/*.{otf,ttf,ttc,otc}', GLOB_BRACE) ?: []) : [] as $f) {
            $key = preg_match('/mincho|serif|ming/i', basename($f)) === 1 ? 'Adobe-Japan1/serif' : 'Adobe-Japan1';
            $out[$key] ??= [$f, 0];
        }
        $win = rtrim((string) (getenv('WINDIR') ?: 'C:/Windows'), '/\\') . '/Fonts/';
        $system = [
            'Adobe-Japan1' => [[$win . 'YuGothR.ttc', 0], [$win . 'YuGothM.ttc', 0], [$win . 'msgothic.ttc', 0],
                ['/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc', 0], ['/usr/share/fonts/noto-cjk/NotoSansCJK-Regular.ttc', 0],
                ['/usr/share/fonts/google-noto-cjk/NotoSansCJK-Regular.ttc', 0], ['/System/Library/Fonts/ヒラギノ角ゴシック W3.ttc', 0]],
            'Adobe-Japan1/serif' => [[$win . 'yumin.ttf', 0], [$win . 'msmincho.ttc', 0],
                ['/usr/share/fonts/opentype/noto/NotoSerifCJK-Regular.ttc', 0], ['/usr/share/fonts/noto-cjk/NotoSerifCJK-Regular.ttc', 0],
                ['/System/Library/Fonts/ヒラギノ明朝 ProN.ttc', 0]],
        ];
        foreach ($system as $key => $list) {
            if (isset($out[$key])) {
                continue;
            }
            foreach ($list as [$file, $index]) {
                if (is_file($file)) {
                    $out[$key] = [$file, $index];
                    break;
                }
            }
        }

        return $out;
    }
}
