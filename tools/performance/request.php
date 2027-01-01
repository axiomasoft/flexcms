<?php

declare(strict_types=1);

use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Render\Release\BlockReleases;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Tests\Support\TestEnvironment;

// Test-only FastCGI entry. The socket and the fixture exist only inside the QA run.
if (PHP_SAPI !== 'fpm-fcgi' || getenv('FLEX_HTTP_PROBE') !== '1' || ! is_file('/tmp/flex-probe/fixture.json')) {
    http_response_code(404);
    exit;
}
$start = hrtime(true);
$cpu = getrusage();
define('LARAVEL_START', microtime(true));
$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$fixture = json_decode(file_get_contents('/tmp/flex-probe/fixture.json'), true, flags: JSON_THROW_ON_ERROR);
$app = require $root.'/bootstrap/app.php';
$queries = [];
$app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($fixture, &$queries): void {
    $app['config']->set([
        'app.key' => 'base64:'.base64_encode(str_repeat('t', 32)),
        'database.default' => 'pgsql',
        'database.connections.pgsql' => ['search_path' => $fixture['schema']] + TestEnvironment::pgConnectionConfig(),
        'cache.default' => 'array',
        'publication.page_cache_store' => 'file',
        'cache.stores.file.path' => isset($_SERVER['HTTP_X_PROBE_COLD']) ? '/tmp/flex-probe/'.bin2hex(random_bytes(8)) : '/tmp/flex-probe/pages',
        'flexcms.installation_id' => $fixture['installation'],
        'flexcms.restore_epoch' => str_repeat('0', 64),
    ]);
    $app['events']->listen(QueryExecuted::class, static function (QueryExecuted $event) use (&$queries): void {
        preg_match('/\bfrom\s+"?([a-z0-9_.]+)/i', $event->sql, $match);
        $queries[] = [$match[1] ?? 'other', $event->time];
    });
});
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$dir = $fixture['directory'];
$app->instance(ConfiguredInstallation::class, new ConfiguredInstallation($fixture['installation'], restoreEpoch: str_repeat('0', 64)));
$app->instance(BlockReleases::class, new BlockReleases($dir.'/releases', $dir.'/views', $dir.'/assets', basePath: $root));
$boot = hrtime(true);
$request = Request::capture();
if (isset($_SERVER['HTTP_X_PROBE_POSTGRES'])) {
    require __DIR__.'/postgres.php';
    $postgres = new PostgresProbe($fixture['schema'], $fixture['installation'], $_SERVER['HTTP_X_PROBE_POSTGRES']);
    $app['events']->listen(QueryExecuted::class, $postgres->capture(...));
}
$response = $kernel->handle($request);
if (isset($postgres)) {
    header('Content-Type: application/json');
    echo json_encode($postgres->report($response), JSON_THROW_ON_ERROR);
    $kernel->terminate($request, $response);
    exit;
}
$end = getrusage();
$cpuMs = 0;
foreach (['ru_utime', 'ru_stime'] as $clock) {
    $cpuMs += ($end[$clock.'.tv_sec'] - $cpu[$clock.'.tv_sec']) * 1000 + ($end[$clock.'.tv_usec'] - $cpu[$clock.'.tv_usec']) / 1000;
}
$response->headers->set('X-Probe', json_encode([
    'boot_ms' => ($boot - $start) / 1e6,
    'peak_bytes' => memory_get_peak_usage(true),
    'cpu_ms' => $cpuMs,
    'worker_max_rss_kib' => $end['ru_maxrss'],
    'postgres' => $fixture['postgres'],
    'classes' => count(get_declared_classes()),
    'files' => count(get_included_files()),
    'sql_ms' => array_sum(array_column($queries, 1)),
    'tables' => array_column($queries, 0),
    'pid' => getmypid(),
    'php' => PHP_VERSION,
    'opcache' => ini_get('opcache.enable'),
], JSON_THROW_ON_ERROR));
$response->send();
$kernel->terminate($request, $response);
