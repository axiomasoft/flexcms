<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    // Runtime C10 has no dependency on the installer composition/autoloader.
    foreach (['Recovery', 'Trust'] as $area) {
        $prefix = 'FlexCMS\\Delivery\\'.$area.'\\';
        if (str_starts_with($class, $prefix)) {
            $file = dirname(__DIR__, 2).'/packages/delivery/src/'.$area.'/'
                .str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) { require_once $file; }
            return;
        }
    }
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
