<?php

declare(strict_types=1);

use FlexCMS\Delivery\Schema\ApplySchema;
use FlexCMS\Delivery\Schema\CompareSchema;
use FlexCMS\Delivery\Schema\DeliverySchemaServiceProvider;
use FlexCMS\Delivery\Schema\PlanSchema;
use FlexCMS\Delivery\Schema\SchemaExecutionHooks;
use FlexCMS\Delivery\Schema\SchemaPolicy;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Packman\Schema\Contracts\Migration\ModuleMigrationBoundary;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSets;

require getcwd().'/vendor/autoload.php';
require dirname(__DIR__, 4).'/packages/delivery/src/Schema/autoload.php';

$app = require getcwd().'/bootstrap/app.php';
$app->register(DeliverySchemaServiceProvider::class);
$app->make(Kernel::class)->bootstrap();

$dbHost = (string) getenv('T02_WORKER_DB_HOST');
$dbName = (string) getenv('T02_WORKER_DB_NAME');
$profile = (string) getenv('PROFILE');
$holdMs = (int) getenv('T02_HOLD_MS');
$signalFile = (string) getenv('T02_SIGNAL_FILE');
$releaseFile = (string) getenv('T02_RELEASE_FILE');

$app['config']->set('database.default', 'pgsql');
$app['config']->set('database.connections.pgsql', [
    'driver' => 'pgsql',
    'host' => $dbHost,
    'port' => '5432',
    'database' => $dbName,
    'username' => 'postgres',
    'password' => 'postgres',
    'charset' => 'utf8',
    'prefix' => '',
    'prefix_indexes' => true,
    'search_path' => 'public',
    'sslmode' => 'prefer',
]);

$setIds = [
    'axiomasoft/packman-modules:tenant',
    'flexcms/delivery:tenant',
    'axiomasoft/corex-media:tenant',
];

$policy = new SchemaPolicy(
    releaseId: 't02-concurrent',
    profile: $profile,
    expectedDatabase: $dbName,
    allowedSetIds: $setIds,
    ownerPrefixes: ['axiomasoft/corex-media' => 'med', 'flexcms/delivery' => 'dlv'],
    packageTablePrefixes: ['axiomasoft/corex-media' => ['med_'], 'flexcms/delivery' => ['dlv_']],
    lockTimeoutMs: 15000,
    statementTimeoutMs: 30000,
);

$planner = new PlanSchema(
    sets: $app->make(SchemaSets::class),
    config: $app->make('config'),
    migrator: $app->make('migrator'),
    policy: $policy,
    moduleBoundaryAvailable: $app->bound(ModuleMigrationBoundary::class),
);

$plan = $planner->handle($setIds, 'pgsql');

$hooks = null;
if ($holdMs > 0 || $signalFile !== '') {
    $signaled = false;
    $hooks = new SchemaExecutionHooks(
        afterLockAcquired: static function (Connection $db, string $groupKey, int $pid, string $xactId) use ($holdMs, $signalFile, $releaseFile, &$signaled): void {
            if ($signaled) {
                return;
            }
            $signaled = true;
            if ($signalFile !== '') {
                file_put_contents($signalFile, json_encode(['pid' => $pid, 'xactId' => $xactId, 'group' => $groupKey], JSON_THROW_ON_ERROR));
            }
            if ($releaseFile !== '') {
                $deadline = microtime(true) + max(2.0, $holdMs / 1000.0);
                while (! is_file($releaseFile) && microtime(true) < $deadline) {
                    usleep(20_000);
                }
            } elseif ($holdMs > 0) {
                usleep($holdMs * 1000);
            }
        },
    );
}

$compare = new CompareSchema($app->make('db'), $app->make(SchemaMigrator::class));
$apply = new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare, $hooks);
$report = $apply->handle($plan);

echo json_encode($report->toArray(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
