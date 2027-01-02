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
 * Outbox consumer that forwards every outbox event to the configured DurableMessagePublisher.
 * Keeps CONSUMER_NAME (`flexcms/foundation:broker_publisher`) so existing receipts prevent duplicate delivery.
 */
#[Internal]
final readonly class BrokerPublisherConsumer implements OutboxEventConsumer
{
    public const string CONSUMER_NAME = 'flexcms/foundation:broker_publisher';

    public function __construct(
        private DurableMessagePublisher $publisher,
        private DataScopeCodec $scopes,
    ) {}

    public function consume(ExecutionContext $context, ClassicOutboxEvent $event): void
    {
        $payload = $event->payload;
        $rawContext = is_array($payload['_context'] ?? null) ? $payload['_context'] : null;
        $eventEpoch = is_string($rawContext['restoreEpoch'] ?? null)
            ? $rawContext['restoreEpoch']
            : (is_string($payload['restoreEpoch'] ?? null) ? $payload['restoreEpoch'] : null);
        if ($eventEpoch !== null && ! hash_equals($context->restoreEpoch, $eventEpoch)) {
            return;
        }

        $envelope = MessageEnvelopeMapper::fromOutboxEvent(
            context: $context,
            event: $event,
            scopes: $this->scopes,
            defaultPrincipalId: self::CONSUMER_NAME,
        );
        if (! hash_equals($context->restoreEpoch, $envelope->scope->restoreEpoch)) {
            return;
        }

        $this->publisher->publish($envelope);
    }
}
