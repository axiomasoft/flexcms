<?php

declare(strict_types=1);

namespace Flex\Foundation\Messaging\Internal;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Data\Contracts\DataScopeCodec;
use Flex\Foundation\Messaging\Contracts\DurableMessagePublisher;
use Flex\Foundation\Messaging\Contracts\OutboxEventConsumer;
use Flex\Foundation\Messaging\Support\MessageEnvelopeMapper;
use Flex\Outbox\Classic\ClassicOutboxEvent;
use Packman\Attributes\Internal;

/**
 * Outbox consumer that forwards every outbox event to the configured DurableMessagePublisher
 * in distributed deployments, replacing the standalone single-consumer relay command.
 */
#[Internal]
final readonly class DistributedBrokerPublisherConsumer implements OutboxEventConsumer
{
    public const string CONSUMER_NAME = 'flexcms/foundation:broker_publisher';

    public function __construct(
        private DurableMessagePublisher $publisher,
        private DataScopeCodec $scopes,
    ) {}

    public function consume(ExecutionContext $context, ClassicOutboxEvent $event): void
    {
        $this->publisher->publish(MessageEnvelopeMapper::fromOutboxEvent(
            context: $context,
            event: $event,
            scopes: $this->scopes,
            defaultPrincipalId: self::CONSUMER_NAME,
        ));
    }
}
