<?php

declare(strict_types=1);

// The developer CLI is loaded by bin/pam-native before any Composer
// autoloader exists, so it registers its own PSR-4 prefix.
spl_autoload_register(static function (string $class): void {
    $prefix = 'Pam\\Native\\Cli\\';
    if (!str_starts_with($class, $prefix)) {
        if ($class === 'Pam\\Native\\Protocol') {
            require dirname(__DIR__) . '/src/Protocol.php';
        }
        return;
    }
    $path = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($path)) {
        require $path;
    }
});
