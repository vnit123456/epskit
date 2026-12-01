<?php

declare(strict_types=1);

// Use Composer's autoloader when the dependencies are installed, otherwise a tiny PSR-4 loader.
$composer = __DIR__ . '/../vendor/autoload.php';
if (is_file($composer)) {
    require $composer;
} else {
    spl_autoload_register(static function (string $class): void {
        $map = ['Epskit\\Tests\\' => __DIR__ . '/', 'Epskit\\' => __DIR__ . '/../src/'];
        foreach ($map as $prefix => $dir) {
            if (str_starts_with($class, $prefix)) {
                $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require $file;
                }

                return;
            }
        }
    });
}
