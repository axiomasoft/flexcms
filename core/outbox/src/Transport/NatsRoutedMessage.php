<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Transport;

use FlexCMS\Kernel\Events\EventEnvelope;

/**
 * Immutable 64-shard NATS JetStream routed trigger/message metadata.
 */
final readonly class NatsRoutedMessage
{
    public function __construct(
        public int $shard,
        public string $streamName,
        public string $subject,
        public string $msgId,
        public string $accountId,
        public int $occurredAtMs,
        public ?EventEnvelope $envelope = null,
    ) {}
}
