<?php

declare(strict_types=1);

/**
 * Isolated actor process for the PostgreSQL concurrency harness.
 * Boots no Laravel application: one work PDO (open transaction) plus one
 * coordination PDO (arrivals + advisory-lock wait).
 */
if ($argc < 2 || ! is_file($argv[1])) {
    fwrite(STDERR, "actor payload file is required\n");
    exit(2);
}

$payload = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$runId = (string) $payload['run_id'];
$actor = (string) $payload['actor'];
$connection = $payload['connection'];
$isolation = (string) $payload['isolation'];
$statementTimeoutMs = (int) $payload['statement_timeout_ms'];
$lockTimeoutMs = (int) $payload['lock_timeout_ms'];
$steps = $payload['steps'];

$dsn = sprintf(
    'pgsql:host=%s;port=%d;dbname=%s',
    $connection['host'],
    (int) $connection['port'],
    $connection['database'],
);
$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_PERSISTENT => false,
    PDO::ATTR_EMULATE_PREPARES => false,
];

$work = new PDO($dsn, (string) $connection['username'], (string) $connection['password'], $options);
$coord = new PDO($dsn, (string) $connection['username'], (string) $connection['password'], $options);

$appName = 'chatom-harness-'.$runId.'-'.$actor;
$work->exec('set application_name = '.$work->quote($appName));
$coord->exec('set application_name = '.$coord->quote($appName.'-coord'));
$work->exec('set statement_timeout = '.$statementTimeoutMs);
$work->exec('set lock_timeout = '.$lockTimeoutMs);
// A barrier wait is idle inside the open transaction. The statement timeout must not kill that wait.
$work->exec('set idle_in_transaction_session_timeout = 0');
$coord->exec('set statement_timeout = '.($statementTimeoutMs + 2000));
$coord->exec('set lock_timeout = '.$lockTimeoutMs);

$backendPid = (int) $work->query('select pg_backend_pid()')->fetchColumn();
$inTxn = false;
$status = 'failed';
$sqlstate = null;
$message = null;

emit(['event' => 'started', 'actor' => $actor, 'backend_pid' => $backendPid, 'os_pid' => getmypid()]);

try {
    foreach ($steps as $step) {
        $op = (string) ($step['op'] ?? '');
        match ($op) {
            'begin' => begin($work, $isolation, $inTxn),
            'exec' => $work->exec((string) $step['sql']),
            'query' => $work->query((string) $step['sql'])->fetchAll(PDO::FETCH_ASSOC),
            'arrive' => arrive($coord, $runId, (string) $step['barrier'], $actor, $backendPid),
            'wait_release' => waitRelease($coord, $runId, (string) $step['barrier'], $actor),
            'insert_or_replay' => insertOrReplay($work, $step, $status),
            'commit' => commit($work, $inTxn, $status),
            'rollback' => rollback($work, $inTxn, $status),
            default => throw new RuntimeException("unknown actor op [{$op}]"),
        };
    }

    if ($inTxn) {
        $work->rollBack();
        $inTxn = false;
        $status = $status === 'failed' ? 'rolled_back' : $status;
    }

    if ($status === 'failed') {
        $status = 'ok';
    }
} catch (PDOException $exception) {
    $sqlstate = (string) $exception->getCode();
    $message = $exception->getMessage();
    $status = $sqlstate === '23505' ? 'unique_violation' : ($sqlstate === '55P03' || $sqlstate === '57014' ? 'timeout' : 'failed');

    if ($inTxn) {
        try {
            $work->rollBack();
        } catch (PDOException) {
            // aborted transaction
        }
    }
} catch (Throwable $exception) {
    $message = $exception->getMessage();
    $status = str_contains(strtolower($message), 'timeout') ? 'timeout' : 'failed';

    if ($inTxn) {
        try {
            $work->rollBack();
        } catch (PDOException) {
            // aborted transaction
        }
    }
}

emit([
    'event' => 'result',
    'actor' => $actor,
    'status' => $status,
    'backend_pid' => $backendPid,
    'os_pid' => getmypid(),
    'sqlstate' => $sqlstate,
    'message' => $message,
]);

exit($status === 'failed' ? 1 : 0);

/**
 * @param  array<string, mixed>  $event
 */
function emit(array $event): void
{
    fwrite(STDOUT, 'HARNESS '.json_encode($event, JSON_THROW_ON_ERROR)."\n");
    fflush(STDOUT);
}

function begin(PDO $work, string $isolation, bool &$inTxn): void
{
    $allowed = ['read committed', 'repeatable read', 'serializable'];

    if (! in_array($isolation, $allowed, true)) {
        throw new RuntimeException("unsupported isolation level [{$isolation}]");
    }

    $work->beginTransaction();
    $inTxn = true;
    $work->exec('set transaction isolation level '.$isolation);
}

function commit(PDO $work, bool &$inTxn, string &$status): void
{
    $work->commit();
    $inTxn = false;

    if ($status !== 'replayed') {
        $status = 'committed';
    }
}

function rollback(PDO $work, bool &$inTxn, string &$status): void
{
    $work->rollBack();
    $inTxn = false;
    $status = 'rolled_back';
}

function insertOrReplay(PDO $work, array $step, string &$status): void
{
    $work->exec('SAVEPOINT chatom_receipt');

    try {
        $work->exec((string) $step['insert']);
        $work->exec('RELEASE SAVEPOINT chatom_receipt');
    } catch (PDOException $exception) {
        if ((string) $exception->getCode() !== '23505') {
            throw $exception;
        }

        $work->exec('ROLLBACK TO SAVEPOINT chatom_receipt');
        $work->query((string) $step['select'])->fetch(PDO::FETCH_ASSOC);
        $work->exec('RELEASE SAVEPOINT chatom_receipt');
        $status = 'replayed';
    }
}

function arrive(PDO $coord, string $runId, string $barrier, string $actor, int $backendPid): void
{
    $statement = $coord->prepare(
        'insert into chatom_harness_barriers (run_id, barrier, actor, backend_pid, os_pid, phase)
         values (:run_id, :barrier, :actor, :backend_pid, :os_pid, :phase)
         on conflict (run_id, barrier, actor) do update set backend_pid = excluded.backend_pid, os_pid = excluded.os_pid, phase = excluded.phase, updated_at = now()',
    );
    $statement->execute([
        'run_id' => $runId,
        'barrier' => $barrier,
        'actor' => $actor,
        'backend_pid' => $backendPid,
        'os_pid' => getmypid(),
        'phase' => 'arrived',
    ]);
    emit(['event' => 'arrived', 'barrier' => $barrier, 'actor' => $actor, 'backend_pid' => $backendPid]);
}

function waitRelease(PDO $coord, string $runId, string $barrier, string $actor): void
{
    $key = $runId.':'.$barrier.':'.$actor.':gate';
    $statement = $coord->prepare('select pg_advisory_lock(hashtextextended(:key, 0))');
    $statement->execute(['key' => $key]);
    $statement->fetch();
    $unlock = $coord->prepare('select pg_advisory_unlock(hashtextextended(:key, 0))');
    $unlock->execute(['key' => $key]);
    $unlock->fetch();
    emit(['event' => 'released', 'barrier' => $barrier, 'actor' => $actor]);
}
