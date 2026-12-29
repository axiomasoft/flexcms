<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Chatom\Testkit\Exceptions\BarrierTimeoutException;
use Chatom\Testkit\Internal\Support\StoredValue;
use Illuminate\Support\Sleep;
use Packman\Attributes\Internal;
use PDO;
use PDOException;

/**
 * Named barrier over PostgreSQL advisory locks plus an arrival table.
 *
 * Locks are coordination only. Pass/fail remains a domain-visible invariant
 * observed after release.
 */
#[Internal]
final readonly class PostgresBarrier
{
    public function __construct(
        private PDO $coordinator,
        private string $runId,
        private int $deadlineMs,
    ) {}

    public function install(): void
    {
        $this->coordinator->exec(
            <<<'SQL'
            create table if not exists chatom_harness_barriers (
                run_id text not null,
                barrier text not null,
                actor text not null,
                backend_pid integer not null,
                os_pid integer,
                phase text not null,
                updated_at timestamptz not null default now(),
                primary key (run_id, barrier, actor)
            )
            SQL
        );
        $this->coordinator->prepare('delete from chatom_harness_barriers where run_id = :run_id')
            ->execute(['run_id' => $this->runId]);
    }

    public function hold(string $barrier, string $actor): void
    {
        $statement = $this->coordinator->prepare('select pg_advisory_lock(hashtextextended(:key, 0))');
        $statement->execute(['key' => $this->gateKey($barrier, $actor)]);
        $statement->fetch();
    }

    public function release(string $barrier, string $actor): void
    {
        $statement = $this->coordinator->prepare('select pg_advisory_unlock(hashtextextended(:key, 0))');
        $statement->execute(['key' => $this->gateKey($barrier, $actor)]);
        $statement->fetch();
    }

    /**
     * @param  list<string>  $actors
     * @return array<string, int> actor => backend_pid
     */
    public function awaitArrivals(string $barrier, array $actors): array
    {
        $deadline = microtime(true) + ($this->deadlineMs / 1000);
        $expected = array_values(array_unique($actors));

        while (microtime(true) < $deadline) {
            $arrived = $this->arrivals($barrier);

            if (count(array_intersect(array_keys($arrived), $expected)) === count($expected)) {
                return $arrived;
            }

            Sleep::usleep(20_000);
        }

        throw new BarrierTimeoutException(
            "Barrier [{$barrier}] for run [{$this->runId}] timed out waiting for arrivals.",
            $this->diagnostics($barrier),
        );
    }

    /**
     * @return array<string, int>
     */
    public function arrivals(string $barrier): array
    {
        $statement = $this->coordinator->prepare(
            'select actor, backend_pid from chatom_harness_barriers where run_id = :run_id and barrier = :barrier and phase = :phase',
        );
        $statement->execute([
            'run_id' => $this->runId,
            'barrier' => $barrier,
            'phase' => 'arrived',
        ]);

        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $raw) {
            $row = StoredValue::map($raw);
            $rows[StoredValue::string($row['actor'])] = StoredValue::integer($row['backend_pid']);
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    public function diagnostics(string $barrier): array
    {
        try {
            $locks = PdoQuery::run($this->coordinator,
                'select pid, locktype, mode, granted from pg_locks where pid in (select backend_pid from chatom_harness_barriers where run_id = '.$this->coordinator->quote($this->runId).')',
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            $locks = [];
        }

        try {
            $statement = $this->coordinator->prepare(
                'select pid, application_name, state, wait_event_type, wait_event from pg_stat_activity where application_name like :prefix',
            );
            $statement->execute(['prefix' => 'chatom-harness-'.$this->runId.'%']);
            $activity = $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            $activity = [];
        }

        return [
            'run_id' => $this->runId,
            'barrier' => $barrier,
            'arrivals' => $this->arrivals($barrier),
            'pg_locks' => $locks,
            'pg_stat_activity' => $activity,
        ];
    }

    /**
     * @param  list<int>  $backendPids
     */
    public function terminateBackends(array $backendPids): void
    {
        foreach ($this->leftoverHarnessBackends() as $backend) {
            $backendPids[] = StoredValue::integer($backend['pid']);
        }

        $statement = $this->coordinator->prepare(
            'select pg_terminate_backend(pid, 1000) from pg_stat_activity
             where pid = :pid
               and datname = current_database()
               and application_name like :prefix
               and pid <> pg_backend_pid()',
        );
        foreach (array_unique(array_filter($backendPids, static fn (int $pid): bool => $pid > 0)) as $pid) {
            try {
                $statement->execute([
                    'pid' => $pid,
                    'prefix' => 'chatom-harness-'.$this->runId.'-%',
                ]);
                $statement->fetch();
            } catch (PDOException) {
                // Backend may already be gone.
            }
        }

        $remaining = $this->leftoverHarnessBackends();

        if ($remaining !== []) {
            throw new BarrierTimeoutException(
                "Harness backends for run [{$this->runId}] did not terminate within the cleanup timeout.",
                ['run_id' => $this->runId, 'pg_stat_activity' => $remaining],
            );
        }
    }

    /** @return list<array<string, mixed>> */
    public function leftoverHarnessBackends(): array
    {
        $statement = $this->coordinator->prepare(
            'select pid, application_name, state from pg_stat_activity
             where datname = current_database()
               and application_name like :prefix
               and pid <> pg_backend_pid()',
        );
        $statement->execute([
            'prefix' => 'chatom-harness-'.$this->runId.'-%',
        ]);

        return array_values(array_map(StoredValue::map(...), $statement->fetchAll(PDO::FETCH_ASSOC)));
    }

    public function cleanup(): void
    {
        try {
            $this->coordinator->prepare('delete from chatom_harness_barriers where run_id = :run_id')
                ->execute(['run_id' => $this->runId]);
        } catch (PDOException) {
            // Table may not exist when install never ran.
        }

        try {
            $this->coordinator->exec('select pg_advisory_unlock_all()');
        } catch (PDOException) {
            // Coordinator connection may already be closed.
        }
    }

    public function gateKey(string $barrier, string $actor): string
    {
        return $this->runId.':'.$barrier.':'.$actor.':gate';
    }
}
