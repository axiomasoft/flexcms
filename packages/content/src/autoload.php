<?php

declare(strict_types=1);

if (!defined('FLEXCMS_CONTENT_AUTOLOADED')) {
    define('FLEXCMS_CONTENT_AUTOLOADED', true);

    spl_autoload_register(static function (string $class): void {
        $map = [
            'FlexCMS\\Content\\Blocks\\' => dirname(__DIR__).'/blocks/',
            'FlexCMS\\Content\\' => __DIR__.'/',
        ];

        foreach ($map as $prefix => $baseDir) {
            if (!str_starts_with($class, $prefix)) {
                continue;
            }
            $relative = substr($class, strlen($prefix));
            $file = $baseDir.str_replace('\\', '/', $relative).'.php';
            if (is_file($file)) {
                require_once $file;
            }
            return;
        }
    });
}
