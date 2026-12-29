<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Chatom\Testkit\Exceptions\BarrierTimeoutException;
use Illuminate\Support\Sleep;
use Packman\Attributes\Internal;
use PDO;
use Throwable;

/**
 * Narrow API: create named process actors, wait on a barrier, release in order,
 * collect typed outcomes, force cleanup.
 */
#[Internal]
final class ConcurrencyScenario
{
    private readonly TestDatabaseIdentity $identity;

    private readonly PDO $coordinator;

    private PostgresBarrier $barrier;

    private readonly string $payloadDirectory;

    /** @var array<string, list<array<string, mixed>>> */
    private array $actors = [];

    /** @var list<ProcessWorker> */
    private array $workers = [];

    private string $isolation = 'read committed';

    private int $statementTimeoutMs = 8_000;

    private int $lockTimeoutMs = 8_000;

    private int $deadlineMs = 8_000;

    /**
     * @param  array<string, mixed>  $config
     */
    private function __construct(
        public readonly string $name,
        public readonly string $runId,
        private readonly array $config,
    ) {
        $this->identity = TestDatabaseGuard::assertSafeForDestructiveWork($config);
        $this->coordinator = TestDatabaseGuard::connect($config);
        $this->coordinator->exec("set application_name = 'chatom-harness-{$this->runId}-coordinator'");
        $this->barrier = new PostgresBarrier(
            coordinator: $this->coordinator,
            runId: $this->runId,
            deadlineMs: $this->deadlineMs,
        );
        $this->barrier->install();
        $this->payloadDirectory = sys_get_temp_dir().'/chatom-harness-'.$this->runId;

        if (! is_dir($this->payloadDirectory) && ! mkdir($this->payloadDirectory, 0700) && ! is_dir($this->payloadDirectory)) {
            throw new BarrierTimeoutException("Unable to create harness payload directory [{$this->payloadDirectory}].");
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function open(string $name, array $config): self
    {
        return new self(
            name: $name,
            runId: bin2hex(random_bytes(8)),
            config: $config,
        );
    }

    public function identity(): TestDatabaseIdentity
    {
        return $this->identity;
    }

    public function isolation(string $level): self
    {
        $this->isolation = $level;

        return $this;
    }

    public function statementTimeoutMs(int $ms): self
    {
        $this->statementTimeoutMs = $ms;

        return $this;
    }

    public function lockTimeoutMs(int $ms): self
    {
        $this->lockTimeoutMs = $ms;
        $this->barrier = new PostgresBarrier(
            coordinator: $this->coordinator,
            runId: $this->runId,
            deadlineMs: $this->deadlineMs,
        );

        return $this;
    }

    public function deadlineMs(int $ms): self
    {
        $this->deadlineMs = $ms;
        $this->barrier = new PostgresBarrier(
            coordinator: $this->coordinator,
            runId: $this->runId,
            deadlineMs: $ms,
        );

        return $this;
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     */
    public function actor(string $id, array $steps): self
    {
        $this->actors[$id] = $steps;

        return $this;
    }

    public function coordinator(): PDO
    {
        return $this->coordinator;
    }

    public function barrier(): PostgresBarrier
    {
        return $this->barrier;
    }

    /**
     * @param  list<string>|null  $releaseOrder
     * @return array<string, ActorOutcome>
     */
    public function run(?array $releaseOrder = null, bool $release = true): array
    {
        $this->startWorkers();
        $actors = array_keys($this->actors);
        $this->barrier->awaitArrivals('ready', $actors);
        $arrivals = $this->barrier->arrivals('ready');
        PhysicalConnection::assertIndependentBackendPids(...array_values($arrivals));

        if (! $release) {
            $waitUntil = microtime(true) + ($this->deadlineMs / 1000);
            while (microtime(true) < $waitUntil) {
                Sleep::usleep(20_000);
            }

            $this->failClosed('Barrier [ready] was not released within the scenario deadline.');
        }

        foreach ($releaseOrder ?? $actors as $actor) {
            $this->barrier->release('ready', $actor);
        }

        return $this->collect();
    }

    /**
     * @return array<string, ActorOutcome>
     */
    public function crashAtReady(string $victim): array
    {
        $this->startWorkers();
        $actors = array_keys($this->actors);
        $this->barrier->awaitArrivals('ready', $actors);
        $arrivals = $this->barrier->arrivals('ready');
        PhysicalConnection::assertIndependentBackendPids(...array_values($arrivals));

        $outcomes = [];
        foreach ($this->workers as $worker) {
            if ($worker->actor === $victim) {
                $outcomes[$worker->actor] = ProcessCrash::kill($worker);

                continue;
            }

            $this->barrier->release('ready', $worker->actor);
        }

        foreach ($this->workers as $worker) {
            if ($worker->actor === $victim) {
                continue;
            }

            $outcomes[$worker->actor] = $worker->wait($this->deadlineMs / 1000);
        }

        $this->cleanup(array_values(array_filter(array_map(
            fn (ActorOutcome $outcome): ?int => $outcome->backendPid,
            $outcomes,
        ), static fn (?int $pid): bool => $pid !== null && $pid !== 0)));

        return $outcomes;
    }

    /**
     * @return array<string, ActorOutcome>
     */
    private function collect(): array
    {
        $outcomes = [];
        $timeout = ($this->deadlineMs / 1000) + 2;
        foreach ($this->workers as $worker) {
            $outcomes[$worker->actor] = $worker->wait($timeout);
        }

        $this->cleanup(array_values(array_filter(array_map(
            fn (ActorOutcome $outcome): ?int => $outcome->backendPid,
            $outcomes,
        ), static fn (?int $pid): bool => $pid !== null && $pid !== 0)));

        return $outcomes;
    }

    private function startWorkers(): void
    {
        $this->barrier->install();
        foreach (array_keys($this->actors) as $actor) {
            $this->barrier->hold('ready', $actor);
        }

        foreach ($this->actors as $id => $steps) {
            $worker = new ProcessWorker(
                actor: $id,
                runId: $this->runId,
                config: $this->config,
                steps: $steps,
                isolation: $this->isolation,
                statementTimeoutMs: $this->statementTimeoutMs,
                lockTimeoutMs: $this->lockTimeoutMs,
                payloadDirectory: $this->payloadDirectory,
            );
            $worker->start();
            $this->workers[] = $worker;
        }
    }

    private function failClosed(string $message): never
    {
        $diagnostics = $this->barrier->diagnostics('ready');
        $pids = array_values($this->barrier->arrivals('ready'));
        foreach ($this->workers as $worker) {
            $worker->kill();

            if ($worker->backendPid() !== null) {
                $pids[] = $worker->backendPid();
            }
        }

        try {
            $this->cleanup($pids);
        } catch (BarrierTimeoutException $exception) {
            $diagnostics['cleanup'] = $exception->diagnostics;
        }

        throw new BarrierTimeoutException($message, $diagnostics);
    }

    /**
     * @param  list<int|null>  $backendPids
     */
    private function cleanup(array $backendPids = []): void
    {
        foreach ($this->workers as $worker) {
            if ($worker->isRunning()) {
                $worker->kill();
            }
        }

        try {
            $this->barrier->terminateBackends(array_values(array_filter($backendPids, fn (?int $pid): bool => is_int($pid) && $pid > 0)));
        } finally {
            $this->barrier->cleanup();
            $this->removePayloadDirectory();
        }
    }

    private function removePayloadDirectory(): void
    {
        if (! is_dir($this->payloadDirectory)) {
            return;
        }

        $files = glob($this->payloadDirectory.'/*');
        foreach ($files === false ? [] : $files as $file) {
            @unlink($file);
        }
        @rmdir($this->payloadDirectory);
    }

    public function createRaceTable(): string
    {
        $table = 'chatom_harness_race_'.$this->runId;
        $this->coordinator->exec("create table {$table} (k text primary key, actor text not null)");

        return $table;
    }

    public function createLockTable(): string
    {
        $table = 'chatom_harness_lock_'.$this->runId;
        $this->coordinator->exec("create table {$table} (id integer primary key, v text not null)");
        $this->coordinator->exec("insert into {$table} (id, v) values (1, 'held')");

        return $table;
    }

    /** @return list<array<string, mixed>> */
    public function leftoverHarnessBackends(): array
    {
        return $this->barrier->leftoverHarnessBackends();
    }

    public function __destruct()
    {
        try {
            $this->cleanup();
        } catch (Throwable) {
            // best-effort process/backend reap
        }
    }
}
