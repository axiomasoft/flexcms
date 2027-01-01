<?php

declare(strict_types=1);

use Flex\Render\Release\BlockReleases;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Tests\Performance\EditorRole;
use Tests\Support\TestEnvironment;

$directory = getenv('FLEX_EDITOR_DIR');
if (PHP_SAPI !== 'fpm-fcgi' || $directory === false || $directory === '' || ! is_file('/tmp/editor/fixture.json')) {
    http_response_code(404);
    exit;
}
$cpu = static function (): int {
    $usage = getrusage();
    if ($usage === false) {
        throw new RuntimeException('FPM resource usage unavailable.');
    }
    foreach (['ru_utime.tv_sec', 'ru_stime.tv_sec', 'ru_utime.tv_usec', 'ru_stime.tv_usec'] as $name) {
        if (! is_int($usage[$name] ?? null)) {
            throw new RuntimeException('Invalid FPM resource counter.');
        }
    }

    /** @var array<string, int> $usage */
    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000000
        + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
};
$start = $cpu();
define('LARAVEL_START', microtime(true));
$root = dirname(__DIR__, 3);
require $root.'/vendor/autoload.php';
/** @var array{schema: string, installation: string, control?: string, dam?: array<string,mixed>} $fixture */
$fixture = json_decode((string) file_get_contents('/tmp/editor/fixture.json'), true, flags: JSON_THROW_ON_ERROR);
$app = require $root.'/bootstrap/app.php';
if (! $app instanceof Application) {
    throw new RuntimeException('Expected an assembled application.');
}
$app->usePublicPath($directory.'/public');
$queries = [];
$app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($fixture, &$queries): void {
    $app['config']->set([
        'database.default' => 'pgsql',
        'database.connections.pgsql' => ['search_path' => $fixture['schema']] + TestEnvironment::pgConnectionConfig(),
        'cache.default' => 'array',
        'session.driver' => 'file',
        'session.files' => '/tmp/editor/sessions',
        'session.secure' => true,
        'flexcms.installation_id' => $fixture['installation'],
        'flexcms.restore_epoch' => str_repeat('0', 64),
    ]);
    if (isset($fixture['dam'], $fixture['control'])) {
        $app['config']->set('database.connections.control', ['search_path' => $fixture['control']] + TestEnvironment::pgConnectionConfig('control'));
        $app['config']->set($fixture['dam']);
    }
    $app['events']->listen(QueryExecuted::class, static function (QueryExecuted $event) use ($fixture, &$queries): void {
        preg_match('/\b(?:from|into|update)\s+"?([a-z0-9_.]+)/i', $event->sql, $match);
        $queries[] = [
            'table' => $match[1] ?? 'other',
            'site_match' => ($match[1] ?? null) === 'site_bindings' && in_array($fixture['installation'], $event->bindings, true),
            'identity' => hash('xxh128', serialize([$event->sql, $event->bindings])),
            'ms' => $event->time,
            'write' => preg_match('/^\s*(update|insert into|delete from)\s+"?cms_drafts\b/i', $event->sql),
        ];
    });
});
require_once __DIR__.'/EditorRole.php';
EditorRole::register($app);
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->instance(BlockReleases::class, new BlockReleases('/tmp/editor/releases', '/tmp/editor/views', '/tmp/editor/assets', basePath: $root));
// Stop immediately before the document lock. Only the CLI fixture moves the handle.
if (is_file($directory.'/move')) {
    $app['db']->connection()->beforeExecuting(static function (string $sql): void {
        if (! str_contains($sql, 'from "cms_documents"') || ! str_contains($sql, 'for update')) {
            return;
        }
        touch('/tmp/editor/locking');
        $deadline = microtime(true) + 5;
        while (! is_file('/tmp/editor/moved')) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Handle transfer timed out.');
            }
            usleep(10000);
        }
    });
}
$request = Request::capture();
$response = $kernel->handle($request);
$response->headers->set('X-Probe', json_encode([
    'cpu_ms' => ($cpu() - $start) / 1000,
    'peak_bytes' => memory_get_peak_usage(true),
    'sql_ms' => array_sum(array_column($queries, 'ms')),
    'sql' => count($queries),
    'resolved_installation' => in_array(true, array_column($queries, 'site_match'), true),
    'duplicates' => count($queries) - count(array_unique(array_column($queries, 'identity'))),
    'tables' => array_count_values(array_column($queries, 'table')),
    'draft_write_attempts' => array_sum(array_column($queries, 'write')),
], JSON_THROW_ON_ERROR));
$response->send();
$kernel->terminate($request, $response);
