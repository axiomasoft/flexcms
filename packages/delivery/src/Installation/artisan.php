#!/usr/bin/env php
<?php

declare(strict_types=1);

use FlexCMS\Delivery\Bootstrap\BootstrapException;
use FlexCMS\Delivery\Installation\Host;
use FlexCMS\Delivery\Installation\InstallCommand;
use FlexCMS\Delivery\Installation\InstallFailure;
use FlexCMS\Delivery\Installation\InstallIntent;
use FlexCMS\Delivery\Trust\TrustException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;

if (($argv[1] ?? '') === 'flexcms:install-stage1') {
    try {
        require_once __DIR__.'/bootstrap/local-autoload.php';
        InstallFailure::check((bool) getenv('FLEXCMS_LOCK_TOKEN'), 'lock_required');
        $intent = InstallIntent::read(__DIR__);
        require_once __DIR__.'/vendor/autoload.php';
        $app = Host::boot($intent);
        $app->instance(InstallIntent::class, $intent);
        $app->make(Kernel::class)->bootstrap();
        $app->make(Kernel::class)->registerCommand(new InstallCommand);
    } catch (BootstrapException|TrustException|InstallFailure $failure) {
        echo json_encode(['ok' => false, 'class' => $failure::class, 'error' => $failure->errorCode ?? $failure->getMessage()]).PHP_EOL;
        exit(1);
    }
} else {
    require __DIR__.'/vendor/autoload.php';
    if (is_file(__DIR__.'/bootstrap/local-autoload.php')) {
        require_once __DIR__.'/bootstrap/local-autoload.php';
    }
    $app = require __DIR__.'/bootstrap/app.php';
    if (! $app instanceof Application) {
        exit(1);
    }
}
$kernel = $app->make(Kernel::class);
$status = $kernel->handle($input = new ArgvInput, new ConsoleOutput);
$kernel->terminate($input, $status);
exit($status);
