<?php

declare(strict_types=1);

$trustAutoload = dirname(__DIR__).'/Trust/autoload.php';
if (is_file($trustAutoload)) {
    require_once $trustAutoload;
}

$installerAutoload = dirname(__DIR__, 4).'/installer/src/autoload.php';
if (is_file($installerAutoload)) {
    require_once $installerAutoload;
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'FlexCMS\\Delivery\\Release\\';
    if (! str_starts_with($class, $prefix)) {
        return;
    }

    $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix)));
    $file = __DIR__.DIRECTORY_SEPARATOR.$relative.'.php';
    if (is_file($file)) {
        require_once $file;
    }
});
