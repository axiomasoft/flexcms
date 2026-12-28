<?php

declare(strict_types=1);
use FlexCMS\Release\LocalAutoload;
use FlexCMS\Render\Themes\BuildTokens;

// Run from the selected profile's /app (vendor is read only).
require getcwd().'/vendor/autoload.php';
if (is_file(getcwd().'/bootstrap/local-autoload.php')) {
    require_once getcwd().'/bootstrap/local-autoload.php';
}
if (! class_exists(BuildTokens::class)) {
    require_once __DIR__.'/../release/LocalAutoload.php';
    LocalAutoload::register(dirname(__DIR__, 2));
}

$options = getopt('', ['source-root:', 'write']);
$sourceRootOpt = $options['source-root'] ?? null;
$root = rtrim(is_string($sourceRootOpt) ? $sourceRootOpt : dirname(__DIR__, 2), '/');
$directories = [$root.'/themes/agency', $root.'/themes/showcase'];
try {
    $builder = new BuildTokens;
    if (isset($options['write'])) {
        // Validate the complete graph before changing either generated manifest.
        foreach ($builder->handle($directories, [$root.'/themes']) as $theme) {
            $json = json_encode($theme['manifest'], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
            if (file_put_contents($theme['path'], $json) !== strlen($json)) {
                throw new RuntimeException('theme_write_failed:'.$theme['path']);
            }
        }
    }
    $builder->verify($directories, [$root.'/themes']);
    echo "theme_tokens_verified\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(1);
}
