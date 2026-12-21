<?php

declare(strict_types=1);

(static function (): void {
    $repoRoot = dirname(__DIR__, 2);
    $prefixes = [
        'FlexCMS\\Render\\' => $repoRoot . '/packages/render/src/',
        'FlexCMS\\Content\\Blocks\\' => $repoRoot . '/packages/content/blocks/',
        'FlexCMS\\Forms\\Blocks\\' => $repoRoot . '/packages/forms/blocks/',
        'FlexCMS\\Forms\\' => $repoRoot . '/packages/forms/src/',
        'Studio\\Pickup\\Blocks\\' => $repoRoot . '/packages/studio-pickup/blocks/',
    ];

    spl_autoload_register(static function (string $class) use ($prefixes): void {
        foreach ($prefixes as $prefix => $baseDir) {
            if (!str_starts_with($class, $prefix)) {
                continue;
            }
            $relative = substr($class, strlen($prefix));
            $file = $baseDir . str_replace('\\', '/', $relative) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    });
})();
