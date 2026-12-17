<?php

declare(strict_types=1);

require_once dirname(__DIR__, 4).'/installer/src/autoload.php';
spl_autoload_register(static function (string $name): void {
    $prefix = 'FlexCMS\\Delivery\\Installation\\';
    if (str_starts_with($name, $prefix)) {
        $file = __DIR__.'/'.substr($name, strlen($prefix)).'.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});
