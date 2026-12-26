<?php

declare(strict_types=1);

use FlexCMS\Delivery\Installation\Host;
use FlexCMS\Delivery\Installation\InstallFailure;
use FlexCMS\Delivery\Installation\InstallIntent;
use FlexCMS\Delivery\Release\DeploymentHealth;
use Illuminate\Contracts\Console\Kernel;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

ini_set('display_errors', '0');
ob_start();
try {
    $tree = getcwd();
    if (is_file("$tree/bootstrap/local-autoload.php")) {
        require_once "$tree/bootstrap/local-autoload.php";
    }
    $private = ($argv[1] ?? '').'/private';
    $host = json_decode(InstallIntent::file($private.'/host.json'), true, flags: JSON_THROW_ON_ERROR);
    $storage = dirname($private).'/shared/storage';
    foreach (['framework/cache', 'framework/views', 'framework/sessions', 'logs', 'bootstrap'] as $dir) {
        InstallFailure::check(is_dir("$storage/$dir"), 'cold_host');
    }
    foreach (['services', 'packages'] as $cache) {
        InstallFailure::check(is_file("$storage/bootstrap/$cache.php"), 'cold_host');
    }
    // Boot the CLI from current, independently of the tree still served by the pool.
    $cli = array_replace($host, ['tree' => $tree, 'plan' => (string) getenv('PROFILE_PLAN_SHA256')]);
    require_once "$tree/vendor/autoload.php";
    $app = Host::application($private, $cli, trim(InstallIntent::file(dirname($private).'/shared/secrets/app.key')));
    $app->make(Kernel::class)->bootstrap();
    $report = $app->make(DeploymentHealth::class)->inspect($private, $host,
        (int) filter_var($argv[2] ?? '', FILTER_VALIDATE_INT));
} catch (Throwable) {
    $report = ['state' => 'failed', 'errors' => ['boot']];
}
ob_end_clean();
echo json_encode($report, JSON_THROW_ON_ERROR)."\n";
exit(match ($report['state']) {
    'ready' => 0,
    'paused' => 2,
    default => 1,
});
