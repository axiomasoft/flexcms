<?php

declare(strict_types=1);

use FlexCMS\Release\LocalAutoload;
use FlexCMS\Render\Themes\CheckOverride;
use FlexCMS\SchemaTool\Studio\StudioUsage;

try {
    if (PHP_SAPI !== 'cli') {
        throw new RuntimeException('CLI only');
    }
    // Run from the prepared profile application, as for the release tools.
    // CheckOverride uses TemplateGuard and its Composer-provided Blade compiler.
    $autoload = getcwd().'/vendor/autoload.php';
    if (! is_file($autoload)) {
        throw new RuntimeException('Run from the prepared application: missing vendor/autoload.php');
    }
    require_once $autoload;
    if (is_file(getcwd().'/bootstrap/local-autoload.php')) {
        require_once getcwd().'/bootstrap/local-autoload.php';
    }
    if (! class_exists(CheckOverride::class)) {
        require_once dirname(__DIR__, 2).'/release/LocalAutoload.php';
        LocalAutoload::register(dirname(__DIR__, 3));
    }
    require_once __DIR__.'/StudioUsage.php';

    $tool = new StudioUsage;
    $result = match ($argv[1] ?? '') {
        'generate' => count($argv) === 5
            ? $tool->generate(StudioUsage::json($argv[2]), $argv[3], $argv[4])
            : throw new RuntimeException('generate description.json variant empty-temp-directory'),
        'report' => count($argv) === 7
            ? $tool->report(StudioUsage::json($argv[2]), StudioUsage::json($argv[3]), $argv[4], $argv[5], $argv[6])
            : throw new RuntimeException('report description.json export.json project field source-root'),
        default => throw new RuntimeException('Use generate or report'),
    };
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}
