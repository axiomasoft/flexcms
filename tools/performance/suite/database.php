<?php

declare(strict_types=1);

use Tests\Support\TestEnvironment;

require __DIR__.'/../vendor/autoload.php';

$prefix = $argv[1] ?? '';
$action = $argv[2] ?? '';
if (getenv('APP_ENV') !== 'testing' || preg_match('/^perf_[a-f0-9]{24}$/D', $prefix) !== 1
    || ! in_array($action, ['check', 'cleanup'], true)) {
    throw new RuntimeException('Expected an isolated suite run in the test environment.');
}

$versions = ['php' => PHP_VERSION, 'opcache_cli' => ini_get('opcache.enable_cli')];
foreach (array_slice($argv ?? [], 3) as $cluster) {
    $port = match ($cluster) {
        'app' => 55431,
        'control' => 55432,
        default => throw new RuntimeException('Unexpected test cluster.'),
    };
    $database = 'test_'.$cluster;
    $config = TestEnvironment::pgConnectionConfig($cluster);
    if ($config['host'] !== '127.0.0.1' || $config['port'] !== $port || $config['database'] !== $database) {
        throw new RuntimeException('Refusing a non-test database target.');
    }
    $pdo = new PDO("pgsql:host=127.0.0.1;port={$port};dbname={$database};connect_timeout=3",
        $config['username'], $config['password']);
    $version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
    $current = $pdo->query('SELECT current_database()');
    if (! is_string($version) || ! str_starts_with($version, '17.')
        || $current === false || $current->fetchColumn() !== $database) {
        throw new RuntimeException('Expected PostgreSQL 17 in the test topology.');
    }
    $versions[$cluster] = $version;
    $schema = $prefix.'_'.$cluster;
    $exists = $pdo->prepare('SELECT 1 FROM pg_namespace WHERE nspname = ?');
    if ($exists === false || ! $exists->execute([$schema])) {
        throw new RuntimeException('Cannot check test schema.');
    }
    if ($exists->fetchColumn() !== false) {
        if ($action !== 'cleanup') {
            throw new RuntimeException('Test schema name already occupied.');
        }
        // Only after a failed fixture teardown, scoped to this exact random run ID.
        $pdo->exec("SET lock_timeout = '2s'");
        $pdo->exec('DROP SCHEMA "'.$schema.'" CASCADE');
        $versions['recovered'][] = $schema;
    }
}
echo json_encode($versions, JSON_THROW_ON_ERROR);
