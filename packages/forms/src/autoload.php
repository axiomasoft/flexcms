<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'FlexCMS\\Forms\\';
    if (str_starts_with($class, $prefix)) {
        $base = str_starts_with($class, 'FlexCMS\\Forms\\Blocks\\') ? dirname(__DIR__).'/blocks/' : __DIR__.'/';
        if ($base !== __DIR__.'/') { $prefix = 'FlexCMS\\Forms\\Blocks\\'; }
        $file = $base.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($file)) { require_once $file; }
    }
});
