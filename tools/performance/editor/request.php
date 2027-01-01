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

if (PHP_SAPI !== 'fpm-fcgi' || ! getenv('FLEX_EDITOR_DIR') || ! is_file('/tmp/editor/fixture.json')) {
    http_response_code(404);
    exit;
}
$cpu = static function (): int {
    $usage = getrusage();

    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000000
        + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
};
$start = $cpu();
define('LARAVEL_START', microtime(true));
$root = dirname(__DIR__, 3);
require $root.'/vendor/autoload.php';
$fixture = json_decode(file_get_contents('/tmp/editor/fixture.json'), true, flags: JSON_THROW_ON_ERROR);
$app = require $root.'/bootstrap/app.php';
$app->usePublicPath(getenv('FLEX_EDITOR_DIR').'/public');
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
    $app['events']->listen(QueryExecuted::class, static function (QueryExecuted $event) use (&$queries): void {
        preg_match('/\b(?:from|into|update)\s+"?([a-z0-9_.]+)/i', $event->sql, $match);
        $queries[] = [
            'table' => $match[1] ?? 'other',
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
if (is_file(getenv('FLEX_EDITOR_DIR').'/move')) {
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
    'duplicates' => count($queries) - count(array_unique(array_column($queries, 'identity'))),
    'tables' => array_count_values(array_column($queries, 'table')),
    'draft_write_attempts' => array_sum(array_column($queries, 'write')),
], JSON_THROW_ON_ERROR));
$response->send();
$kernel->terminate($request, $response);
