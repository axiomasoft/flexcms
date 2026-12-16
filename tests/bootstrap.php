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

require_once $repoRoot . '/packages/render/autoload.php';
