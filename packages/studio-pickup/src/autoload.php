<?php

declare(strict_types=1);

if (! defined('STUDIO_PICKUP_AUTOLOADED')) {
    define('STUDIO_PICKUP_AUTOLOADED', true);

    spl_autoload_register(static function (string $class): void {
        $packageRoot = dirname(__DIR__);
        $repoRoot = dirname($packageRoot, 2);

        $prefixes = [
            'Studio\\Pickup\\LegacyV1\\' => $packageRoot.'/tests/Fixtures/v1-code/',
            'Studio\\Pickup\\Blocks\\' => $packageRoot.'/blocks/',
            'Studio\\Pickup\\' => $packageRoot.'/src/',
            'FlexCMS\\SchemaTool\\' => $repoRoot.'/tools/schema/',
        ];

        foreach ($prefixes as $prefix => $baseDir) {
            if (! str_starts_with($class, $prefix)) {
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
