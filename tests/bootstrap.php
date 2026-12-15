<?php

declare(strict_types=1);

$repoRoot = dirname(__DIR__);
$candidates = [
    getcwd() . '/vendor/autoload.php',
    $repoRoot . '/vendor/autoload.php',
];

$autoloaded = false;
foreach ($candidates as $candidate) {
    if (is_file($candidate)) {
        require_once $candidate;
        $autoloaded = true;
        break;
    }
}

if (!$autoloaded) {
    fwrite(STDERR, "Unable to locate vendor/autoload.php\n");
    exit(1);
}

$prefixes = [
    'FlexCMS\\Render\\' => $repoRoot . '/packages/render/src/',
    'FlexCMS\\Content\\Blocks\\' => $repoRoot . '/packages/content/blocks/',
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
