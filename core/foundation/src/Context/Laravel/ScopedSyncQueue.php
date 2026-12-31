<?php

declare(strict_types=1);

namespace Flex\Foundation\Context\Laravel;

use Illuminate\Queue\SyncQueue;
use Packman\Attributes\Internal;
use ReflectionMethod;

/** Freeze work while its producer scope is current, including before deferred synchronous execution. */
#[Internal]
final class ScopedSyncQueue extends SyncQueue
{
    /**
     * @param  object|string  $job
     * @param  ?string  $queue
     */
    public function push($job, $data = '', $queue = null)
    {
        $prepared = new FrozenQueuePayload(parent::createPayload($job, $queue ?? '', $data));

        if (is_string($job)) {
            return parent::push($job, $prepared, $queue);
        }

        return (new ReflectionMethod(SyncQueue::class, 'push'))->invoke($this, $job, $prepared, $queue);
    }

    protected function createPayload($job, $queue, $data = '', $delay = null)
    {
        return $data instanceof FrozenQueuePayload ? $data->json : parent::createPayload($job, $queue, $data, $delay);
    }
}
