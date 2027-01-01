<?php

declare(strict_types=1);

use Flex\Schema\Analysis\MigrationTableNames;
use Flex\Schema\Data\SchemaCatalogSnapshot;
use Flex\Schema\Data\SchemaExecutionHooks;
use Flex\Schema\Data\SchemaPolicy;
use Flex\Schema\Execution\ApplySchema;
use Flex\Schema\Execution\CompareSchema;
use Flex\Schema\Execution\PlanSchema;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Packman\Schema\Contracts\Migration\ModuleMigrationBoundary;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSets;

require getcwd().'/vendor/autoload.php';

$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$dbHost = (string) getenv('T02_WORKER_DB_HOST');
$dbName = (string) getenv('T02_WORKER_DB_NAME');
$connAlias = (string) (getenv('T02_WORKER_CONN_ALIAS') ?: 'pgsql');
$profile = (string) getenv('PROFILE');
$holdMs = (int) getenv('T02_HOLD_MS');
$signalFile = (string) getenv('T02_SIGNAL_FILE');
$releaseFile = (string) getenv('T02_RELEASE_FILE');
$pauseBetweenGroups = (string) getenv('T02_PAUSE_BETWEEN_GROUPS') === '1';

$app['config']->set('database.default', $connAlias);
$app['config']->set("database.connections.{$connAlias}", [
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

$mapPath = getcwd().'/profiles/schema-map.json';
/** @var array<string, mixed> $map */
$map = json_decode((string) file_get_contents($mapPath), true, flags: JSON_THROW_ON_ERROR);
$profileSpec = $map['profiles'][$profile];
$connSpec = $profileSpec['connections']['app'];
$setIds = $connSpec['allowedSetIds'];

$basePath = $app->basePath();
$trustedRoots = ['flexcms/delivery' => $basePath.'/packages/delivery'];
foreach ($profileSpec['sets'] as $setSpec) {
    $pkg = (string) $setSpec['package'];
    if ($pkg === 'flexcms/sites') {
        $trustedRoots[$pkg] = $basePath.'/packages/'.basename($pkg);
    } elseif ($pkg !== 'flexcms/delivery') {
        $trustedRoots[$pkg] = $basePath.'/vendor/'.$pkg;
    }
}

$baselines = $map['catalogBaselines'] ?? [];
$resolveCat = static fn (mixed $e): array => is_string($e) ? $baselines[$e] : $e;
$expectedCatalog = SchemaCatalogSnapshot::fromNormalizedArray($resolveCat($connSpec['expectedCatalog']), $connAlias, $dbName, 'public');
$intermediateCatalogs = [];
foreach ($connSpec['intermediateCatalogs'] as $k => $raw) {
    $intermediateCatalogs[$k] = SchemaCatalogSnapshot::fromNormalizedArray($resolveCat($raw), $connAlias, $dbName, 'public');
}

$policy = new SchemaPolicy(
    releaseId: 't02-concurrent',
    profile: $profile,
    expectedDatabase: $dbName,
    allowedSetIds: $setIds,
    trustedRoots: $trustedRoots,
    ownerPrefixes: $profileSpec['ownerPrefixes'],
    frozenMigrationHashes: $connSpec['migrationHashes'],
    packageTablePrefixes: $profileSpec['packageTablePrefixes'],
    expectedCatalog: $expectedCatalog,
    lockTimeoutMs: 15000,
    statementTimeoutMs: 30000,
    expectedSets: $profileSpec['sets'],
    intermediateCatalogs: $intermediateCatalogs,
);

$planner = new PlanSchema(
    sets: $app->make(SchemaSets::class),
    config: $app->make('config'),
    tables: $app->make(MigrationTableNames::class),
    migrator: $app->make('migrator'),
    policy: $policy,
    moduleBoundaryAvailable: $app->bound(ModuleMigrationBoundary::class),
);

$plan = $planner->handle($setIds, $connAlias);

$hooks = null;
if ($holdMs > 0 || $signalFile !== '') {
    $capturedPid = null;
    $signaled = false;
    $hooks = new SchemaExecutionHooks(
        afterLockAcquired: static function (Connection $db, string $groupKey, int $pid, string $xactId) use (
            $holdMs,
            $signalFile,
            $releaseFile,
            $pauseBetweenGroups,
            &$capturedPid,
            &$signaled,
        ): void {
            $capturedPid ??= $pid;
            if ($pauseBetweenGroups || $signaled) {
                return;
            }
            $signaled = true;
            if ($signalFile !== '') {
                file_put_contents($signalFile, json_encode(['pid' => $pid, 'xactId' => $xactId, 'group' => $groupKey, 'phase' => 'in_group'], JSON_THROW_ON_ERROR));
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
        afterCommitBeforeReturn: $pauseBetweenGroups ? static function (string $groupKey) use (
            $holdMs,
            $signalFile,
            $releaseFile,
            &$capturedPid,
            &$signaled,
        ): void {
            if ($signaled || $groupKey !== 'tenant:platform') {
                return;
            }
            $signaled = true;
            if ($signalFile !== '') {
                file_put_contents($signalFile, json_encode(['pid' => $capturedPid, 'group' => $groupKey, 'phase' => 'between_groups'], JSON_THROW_ON_ERROR));
            }
            if ($releaseFile !== '') {
                $deadline = microtime(true) + max(2.0, $holdMs / 1000.0);
                while (! is_file($releaseFile) && microtime(true) < $deadline) {
                    usleep(20_000);
                }
            } elseif ($holdMs > 0) {
                usleep($holdMs * 1000);
            }
        } : null,
    );
}

$compare = new CompareSchema($app->make('db'), $app->make(SchemaMigrator::class));
$apply = new ApplySchema($app->make('db'), $app->make(SchemaMigrator::class), $compare, $hooks);
$report = $apply->handle($plan);

echo json_encode($report->toArray(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
