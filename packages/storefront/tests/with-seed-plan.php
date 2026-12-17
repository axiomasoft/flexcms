<?php

declare(strict_types=1);

use FlexStore\Storefront\Tests\SeedInstallation;
use Symfony\Component\Process\Process;

require_once getcwd().'/vendor/autoload.php';
require_once __DIR__.'/SeedInstallation.php';

// Like Stage 1, PHPUnit must be a direct child of the process holding install.lock.
exit(SeedInstallation::run(static function ($state, array $env) use ($argv): int {
    $phpunit = new Process([PHP_BINARY, '-d', 'memory_limit=512M', '-d', 'display_errors=stderr',
        'vendor/bin/phpunit', ...array_slice($argv, 1)], getcwd(), $env, timeout: null);
    $output = static fn ($type, $line) => fwrite($type === Process::OUT ? STDOUT : STDERR, $line);
    if (!is_file('packages/extensions/src/autoload.php')) {
        return $phpunit->run($output);
    }

    // Recovery adds a module to the test host only. Keep it out of the signed profile.
    $cache = 'bootstrap/cache/modules.php';
    $original = file_get_contents($cache);
    try {
        (new Process([PHP_BINARY, '-d', 'memory_limit=512M', 'artisan', 'modules:compile']))->mustRun($output);
        return $phpunit->run($output);
    } finally {
        file_put_contents($cache, $original);
    }
}));
