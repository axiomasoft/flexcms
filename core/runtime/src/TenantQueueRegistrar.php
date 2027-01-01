<?php

declare(strict_types=1);

namespace Flex\Runtime;

use Flex\Outbox\DirtySet\RuntimePoisonedException;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobPopping;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\ConfigurationUrlParser;
use LogicException;

final readonly class TenantQueueRegistrar
{
    public function __construct(
        private Repository $config,
        private Dispatcher $events,
        private ConnectionHygiene $hygiene,
        private ProgressHeartbeat $heartbeat,
    ) {}

    public static function assertBootInvariants(Repository $config): void
    {
        // Laravel lets a URL override discrete options, including the driver.
        /** @var array<string, mixed> $connection */
        $connection = $config->array('database.connections.central');
        $central = (new ConfigurationUrlParser)->parseConfiguration($connection);
        if ($config->boolean('queue.connections.database.after_commit')
            || $config->boolean('queue.connections.sync.after_commit')
            || $config->string('queue.failed.database') !== 'central'
            || ($central['driver'] ?? null) !== 'pgsql'
            || ! is_string($central['database'] ?? null) || trim($central['database']) === ''
            || ! is_string($central['username'] ?? null) || trim($central['username']) === '') {
            throw new LogicException('Distributed queues require immediate dispatch and a central PostgreSQL failure store.');
        }

        $stores = $config->array('tenant.central_cache_stores');
        if (! array_is_list($stores) || count($stores) !== 1 || ! is_string($stores[0]) || trim($stores[0]) === '') {
            throw new LogicException('Exactly one central cache store must be configured.');
        }

        // A queue worker can reset the tenant database between jobs. Control locks must survive the reset.
        $configured = $config->array('cache.stores');
        $store = $configured[$stores[0]] ?? null;
        if (! is_array($store) || ! is_string($store['driver'] ?? null)
            || in_array($store['driver'], ['', 'array', 'null', 'file'], true)
            || ($store['driver'] === 'database' && (($store['connection'] ?? null) !== 'central'
                || ($store['lock_connection'] ?? 'central') !== 'central'))) {
            throw new LogicException('The queue control cache must resolve outside the tenant database.');
        }
    }

    public function register(): void
    {
        self::assertBootInvariants($this->config);
        $this->events->listen(JobPopping::class, fn () => $this->finishFrame());
        $this->events->listen(JobProcessing::class, function (JobProcessing $event): void {
            $this->reset();
            if (($event->job->payload()['job'] ?? null) !== QueueContextBoundary::JOB) {
                // Stop before Laravel can resolve arbitrary job/failure handlers.
                exit(1);
            }
        });
        $this->events->listen(JobProcessed::class, fn () => $this->finishFrame());
        $this->events->listen(JobExceptionOccurred::class, function (JobExceptionOccurred $event): void {
            if ($event->exception instanceof RuntimePoisonedException) {
                RuntimeServiceProvider::abortPoisoned($event->exception);
            }
            $this->finishFrame();
        });
    }

    private function finishFrame(): void
    {
        $this->reset();
        $this->heartbeat->mark('worker');
    }

    private function reset(): void
    {
        try {
            $this->hygiene->resetAll();
        } catch (RuntimePoisonedException $failure) {
            RuntimeServiceProvider::abortPoisoned($failure);
        }
    }
}
