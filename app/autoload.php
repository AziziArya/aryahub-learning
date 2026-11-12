<?php
declare(strict_types=1);

// Minimal PSR-4 autoloader: no Composer is needed (shared hosting without SSH cannot run it).
spl_autoload_register(static function (string $class): void {
    $prefix = 'AryaHub\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
