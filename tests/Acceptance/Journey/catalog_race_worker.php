<?php

declare(strict_types=1);

use FlexCMS\Schema\Execution\ApplySchema;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Tests\Support\TestEnvironment;

/**
 * CLI worker for 2-process PG 17 catalog race equivalence verification.
 * Usage: php catalog_race_worker.php <spec-json-file>
 */
$cliArgs = is_array($_SERVER['argv'] ?? null) ? array_values(array_filter($_SERVER['argv'], 'is_string')) : [];
if (count($cliArgs) < 2) {
    fwrite(STDERR, "Usage: catalog_race_worker.php <spec-json-file>\n");
    exit(2);
}

$repoRoot = dirname(__DIR__, 3);
require_once $repoRoot.'/vendor/autoload.php';

$specRaw = file_get_contents($cliArgs[1]);
if ($specRaw === false) {
    fwrite(STDERR, "Unreadable spec file\n");
    exit(2);
}
/** @var array{workerId: string, barrierDir: string, schema: string, migrations: list<string>} $spec */
$spec = json_decode($specRaw, true, flags: JSON_THROW_ON_ERROR);

$app = new Application($repoRoot);
Container::setInstance($app);
Facade::clearResolvedInstances();
Facade::setFacadeApplication($app);

$events = new Dispatcher($app);
$capsule = new Capsule($app);
$pgConfig = TestEnvironment::pgConnectionConfig('app');
$capsule->addConnection($pgConfig, 'pgsql');
$capsule->getDatabaseManager()->setDefaultConnection('pgsql');
$capsule->setEventDispatcher($events);
$capsule->setAsGlobal();
$capsule->bootEloquent();

$app->instance('db', $capsule->getDatabaseManager());
$app->instance('db.schema', $capsule->getConnection('pgsql')->getSchemaBuilder());
$app->instance('db.connection', $capsule->getConnection('pgsql'));

$conn = $capsule->getConnection('pgsql');
$dbName = (string) ($pgConfig['database'] ?? 'postgres');
$schema = $spec['schema'];
$lockKey = ApplySchema::advisoryLockKey($dbName, $schema);

$pidRow = $conn->selectOne('SELECT pg_backend_pid() AS pid');
$pgPid = is_object($pidRow) && isset($pidRow->pid) && is_numeric($pidRow->pid) ? (int) $pidRow->pid : 0;

$readyFile = $spec['barrierDir'].'/ready.'.$spec['workerId'];
file_put_contents($readyFile.'.tmp', json_encode(['workerId' => $spec['workerId'], 'pgPid' => $pgPid], JSON_THROW_ON_ERROR));
rename($readyFile.'.tmp', $readyFile);

$goFile = $spec['barrierDir'].'/go';
$deadline = hrtime(true) + 15_000_000_000;
while (! is_file($goFile)) {
    if (hrtime(true) > $deadline) {
        fwrite(STDERR, "Barrier timeout waiting for {$goFile}\n");
        exit(3);
    }
    usleep(500);
}

$applied = [];
$conn->select('SELECT pg_advisory_lock(?)', [$lockKey]);
try {
    $conn->statement("SET search_path TO {$schema}, public, pg_temp");
    $conn->statement(<<<'SQL'
        CREATE TABLE IF NOT EXISTS migrations (
            id serial PRIMARY KEY,
            migration varchar(255) NOT NULL UNIQUE,
            batch integer NOT NULL
        )
        SQL);

    /** @var list<string> $existing */
    $existing = array_map(
        static fn (mixed $v): string => is_string($v) ? $v : '',
        $conn->table('migrations')->pluck('migration')->all(),
    );
    $existingSet = array_fill_keys($existing, true);

    foreach ($spec['migrations'] as $relPath) {
        $name = basename($relPath, '.php');
        if (isset($existingSet[$name])) {
            continue;
        }
        $conn->beginTransaction();
        try {
            $mig = require $repoRoot.'/'.$relPath;
            if (! is_object($mig) || ! method_exists($mig, 'up')) {
                throw new RuntimeException("Invalid migration: {$relPath}");
            }
            $mig->up();
            $conn->table('migrations')->insert(['migration' => $name, 'batch' => 1]);
            $conn->commit();
            $applied[] = $name;
        } catch (Throwable $e) {
            if ($conn->transactionLevel() > 0) {
                $conn->rollBack();
            }
            throw $e;
        }
    }
} finally {
    $conn->select('SELECT pg_advisory_unlock(?)', [$lockKey]);
    $conn->disconnect();
}

echo json_encode([
    'workerId' => $spec['workerId'],
    'pgPid' => $pgPid,
    'appliedCount' => count($applied),
    'applied' => $applied,
], JSON_THROW_ON_ERROR)."\n";
