<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Queue;

use Illuminate\Queue\QueueManager;
use Packman\Attributes\Internal;
use Tenant\Contracts\Context\ContextCodec;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ContextReference;
use Tenant\Data\Context\FrozenDispatch;
use Tenant\Data\Context\Purpose;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Queue\ContextDispatcher;
use Tenant\Laravel\Queue\QueueRegistry;
use Tenant\Laravel\Queue\ScalarJob;
use WeakMap;

/** @internal Explicit capture plus fresh enqueue admission under the original target. */
#[Internal]
final readonly class LaravelContextDispatcher implements ContextDispatcher
{
    /** @var WeakMap<ContextReference, string> */
    private WeakMap $encoded;

    public function __construct(private TenantRuntime $runtime, private ContextCodec $codec, private QueueRegistry $registry, private QueueManager $queues)
    {
        $this->encoded = new WeakMap;
    }

    public function freezeTenant(ContextReference $reference, Purpose $purpose): FrozenDispatch
    {
        if ($reference->mode === IsolationMode::Central) {
            throw new TenantFailure('denied');
        }
        $wire = $this->codec->encode($reference);
        $this->runtime->run($this->registry->selection($reference), $purpose, static fn (): null => null);
        $this->encoded[$reference] = $wire;

        return new FrozenDispatch($reference, $purpose);
    }

    public function freezeCentral(Purpose $purpose): FrozenDispatch
    {
        return new FrozenDispatch(ContextReference::central($this->registry->centralProfile), $purpose);
    }

    public function enqueue(FrozenDispatch $intent, object $job): void
    {
        if (! $job instanceof ScalarJob || ! in_array($job->connection, ['sync', 'database'], true)) {
            throw new TenantFailure('denied');
        }
        ScalarPayload::data($job->data);
        $this->registry->authorize($job->producer, $job->handler, $intent->purpose);
        $this->runtime->run($this->registry->selection($intent->reference, $job->handler), $intent->purpose, function () use ($intent, $job): void {
            $this->registry->admit($job->producer, $job->handler, $intent->purpose, $job->data);
        });
        $wire = $this->encoded[$intent->reference] ?? null;
        $data = FrozenIntent::payload($intent, $job, $this->codec, $this->registry, $wire);
        $connection = $this->queues->connection($job->connection);
        if ($job->delay !== null) {
            $connection->later($job->delay, ScalarHandler::class.'@fire', $data, $job->queue);
        } else {
            $connection->push(ScalarHandler::class.'@fire', $data, $job->queue);
        }
    }
}
