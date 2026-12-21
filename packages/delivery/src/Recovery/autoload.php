<?php

declare(strict_types=1);

require_once dirname(__DIR__, 4).'/installer/src/autoload.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'FlexCMS\\Delivery\\Recovery\\';
    if (! str_starts_with($class, $prefix)) {
        return;
    }

    $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix)));
    $file = __DIR__.DIRECTORY_SEPARATOR.$relative.'.php';
    if (is_file($file)) {
        require_once $file;
    }
});
