<?php

declare(strict_types=1);

namespace Epskit\Render;

use Epskit\EpskitException;

/**
 * Finds PDFium for this computer and returns a renderer: the library through FFI when FFI is enabled
 * (fast, in-process), else the pdfium-cli program (works without any php.ini change).
 *
 * epskit bundles PDFium for Windows x64 and Linux x64 in resources/pdfium/<platform>/ (lib/ and bin/).
 * Another copy can be used by passing its path, or with the EPSKIT_PDFIUM environment variable; such a
 * folder holds lib/pdfium.dll | lib/libpdfium.so | lib/libpdfium.dylib and/or bin/pdfium(.exe), or one
 * such folder per platform (win-x64, linux-x64, mac-arm64…).
 */
final class Pdfium
{
    /** The PDFium builds bundled with epskit. */
    public const BUNDLED = __DIR__ . '/../../resources/pdfium';

    /**
     * Renderer for this computer; throws when no PDFium is found.
     *
     * @param string|null $path a PDFium folder, library or program; null: EPSKIT_PDFIUM, then the bundled builds
     * @param bool $program use the program even when FFI is enabled (a separate process: slower, but isolated)
     */
    public static function renderer(?string $path = null, bool $program = false): PdfRenderer
    {
        $candidates = $path !== null ? [$path] : array_values(array_filter([getenv('EPSKIT_PDFIUM') ?: null, self::BUNDLED]));
        $errors = [];
        foreach ($candidates as $dir) {
            [$lib, $cli] = self::files($dir);
            if ($lib !== null && !$program && PdfiumFfi::ffiEnabled() && extension_loaded('gd')) {
                try {
                    return new PdfiumFfi($lib);
                } catch (EpskitException $e) {
                    $errors[] = $e->getMessage();
                }
            }
            if ($cli !== null) {
                try {
                    return new PdfiumCli($cli);
                } catch (EpskitException $e) {
                    $errors[] = $e->getMessage();
                }
            }
        }
        throw new EpskitException('PDFium not found for ' . self::platform() . ' in ' . implode(', ', $candidates)
            . ($errors !== [] ? ' (' . implode('; ', $errors) . ')' : ''));
    }

    /** Platform name of the bundled builds: win-x64, linux-x64, linux-arm64, linux-musl-x64, mac-arm64… */
    public static function platform(): string
    {
        $machine = strtolower(php_uname('m'));
        $arch = in_array($machine, ['arm64', 'aarch64'], true) ? 'arm64' : (in_array($machine, ['x86', 'i386', 'i686'], true) ? 'x86' : 'x64');

        return match (PHP_OS_FAMILY) {
            'Windows' => 'win-' . $arch,
            'Darwin' => 'mac-' . $arch,
            default => (is_file('/lib/ld-musl-x86_64.so.1') || is_file('/lib/ld-musl-aarch64.so.1') ? 'linux-musl-' : 'linux-') . $arch,
        };
    }

    /** @return array{?string, ?string} library and executable found at $path */
    private static function files(string $path): array
    {
        $libName = match (PHP_OS_FAMILY) {
            'Windows' => 'pdfium.dll',
            'Darwin' => 'libpdfium.dylib',
            default => 'libpdfium.so',
        };
        $exeName = PHP_OS_FAMILY === 'Windows' ? 'pdfium.exe' : 'pdfium';
        if (is_file($path)) {
            $base = basename($path);

            return $base === $libName || str_ends_with($base, '.dll') || str_ends_with($base, '.so') || str_ends_with($base, '.dylib')
                ? [$path, null] : [null, $path];
        }
        foreach ([$path, $path . '/' . self::platform()] as $dir) {
            $lib = $dir . '/lib/' . $libName;
            $exe = $dir . '/bin/' . $exeName;
            $found = [is_file($lib) ? $lib : null, is_file($exe) ? $exe : null];
            if ($found !== [null, null]) {
                return $found;
            }
        }

        return [null, null];
    }
}
