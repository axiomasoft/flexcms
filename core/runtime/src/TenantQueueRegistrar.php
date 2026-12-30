<?php

declare(strict_types=1);

namespace FlexCMS\Runtime;

use FlexCMS\Outbox\DirtySet\RuntimePoisonedException;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobPopping;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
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
        $stores = $config->get('tenant.central_cache_stores');
        $storeList = is_array($stores) && array_is_list($stores) ? $stores : null;
        if ($config->get('queue.connections.database.after_commit') !== false
            || $config->get('queue.connections.sync.after_commit') !== false
            || $config->get('queue.failed.database') !== 'central'
            || $storeList === null || count($storeList) !== 1
            || ! is_string($storeList[0]) || trim($storeList[0]) === '') {
            throw new LogicException('Unsafe tenant queue or central cache configuration.');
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
