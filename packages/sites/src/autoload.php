<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    foreach (['FlexCMS\\Sites\\' => __DIR__, 'App\\Bridge\\Admin\\' => dirname(__DIR__, 3).'/bootstrap/Admin'] as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = $dir.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    }
});
