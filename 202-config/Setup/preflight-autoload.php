<?php

declare(strict_types=1);

// Prosper202's own classes without vendor/, whose absence is one of the things
// the preflight reports.
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'Prosper202\\')) {
        return;
    }
    $file = dirname(__DIR__) . '/' . str_replace('\\', '/', substr($class, strlen('Prosper202\\'))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
