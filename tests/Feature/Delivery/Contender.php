<?php

declare(strict_types=1);

[$config, $step] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$pdo = new PDO("pgsql:host={$config['host']};dbname={$config['database']}", $config['username'], $config['password']);
if (getenv('FLEXCMS_DISPOSABLE_TEST_DB') !== '1' || $pdo->query('select current_database()')->fetchColumn() !== 't06_app') {
    exit(3);
}
$pdo->beginTransaction();
$pdo->exec("set local lock_timeout='1000ms'");
echo $pdo->query('select pg_backend_pid()')->fetchColumn()."\n";
try {
    $stmt = $pdo->prepare('insert into dlv_steps (installation_id, operation_id, step, site_id, input_hash, attempt, stage, updated_at)
        values (?,?,?,?,?,1,\'started\',now())');
    $stmt->execute([$step['installation_id'], $step['operation_id'], $step['step'], $step['site_id'], $step['input_hash']]);
    exit(2);
} catch (PDOException $e) {
    echo $e::class.' '.$e->getCode();
} finally {
    $pdo->rollBack();
}
