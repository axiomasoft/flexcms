<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    if ($class === 'App\\Providers\\PublicationBindings') {
        $file = dirname(__DIR__).'/Providers/PublicationBindings.php';
        if (is_file($file)) {
            require_once $file;
        }
        return;
    }

    $prefix = 'App\\Publication\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $path = __DIR__.'/'.str_replace('\\', '/', $relative).'.php';
    if (is_file($path)) {
        require_once $path;
    }
});
