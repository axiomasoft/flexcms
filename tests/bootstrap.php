<?php

declare(strict_types=1);
use FlexCMS\Release\LocalAutoload;
use FlexCMS\Render\CompileBlocks;

$repoRoot = dirname(__DIR__);
$candidates = [
    getcwd().'/vendor/autoload.php',
    $repoRoot.'/vendor/autoload.php',
];

$autoloaded = false;
foreach ($candidates as $candidate) {
    if (is_file($candidate)) {
        require_once $candidate;
        $autoloaded = true;
        break;
    }
}

if (! $autoloaded) {
    fwrite(STDERR, "Unable to locate vendor/autoload.php\n");
    exit(1);
}

if (is_file(getcwd().'/bootstrap/local-autoload.php')) {
    require_once getcwd().'/bootstrap/local-autoload.php';
}
if (! class_exists(CompileBlocks::class)) {
    require_once $repoRoot.'/tools/release/LocalAutoload.php';
    LocalAutoload::register($repoRoot);
}
