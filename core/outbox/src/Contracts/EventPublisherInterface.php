<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Contracts;

use FlexCMS\Kernel\Events\EventEnvelope;
use Illuminate\Database\ConnectionInterface;

/**
 * Transactional outbox publication boundary allowing transparent swap from PG+Redis Dirty-Set
 * to trigger-gated 64-shard NATS JetStream without touching domain callers.
 */
interface EventPublisherInterface
{
    /**
     * Persists the event inside the caller's DB transaction and schedules post-commit signaling
     * strictly outside open database transactions.
     *
     * @param  list<string>  $consumers
     */
    public function publish(ConnectionInterface $db, EventEnvelope $envelope, array $consumers = []): OutboxPublishReceipt;
}
