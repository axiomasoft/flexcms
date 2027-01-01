<?php

declare(strict_types=1);

namespace Flex\Publication\Events;

use DateTimeImmutable;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\RecordRef;
use Flex\Foundation\Messaging\Contracts\OutboxEventConsumer;
use Flex\Foundation\Messaging\Data\MessageEnvelope;
use Flex\Foundation\Messaging\Data\MessagePayload;
use Flex\Foundation\Messaging\Enums\PiiClass;
use Flex\Outbox\Classic\ClassicOutboxEvent;

/**
 * Outbox consumer adapting `publication.released` v1 rows into WarmPublishedPage.
 */
final readonly class WarmPublishedPageConsumer implements OutboxEventConsumer
{
    public const string CONSUMER_NAME = 'flexcms/publication:warm_published_page';

    public function __construct(
        private WarmPublishedPage $warmer,
    ) {}

    public function consume(ExecutionContext $context, ClassicOutboxEvent $event): void
    {
        $payload = $event->payload;
        unset($payload['_context'], $payload['_eventVersion'], $payload['_messaging']);

        $eventEpoch = is_string($payload['restoreEpoch'] ?? null)
            && preg_match('/\A[0-9a-f]{64}\z/D', $payload['restoreEpoch']) === 1
            ? $payload['restoreEpoch']
            : $context->restoreEpoch;

        $dataScope = new DataScope(
            deploymentId: $context->installationId,
            accountId: $context->tenantId,
            workspaceId: $context->scope->scopeId,
            bindingId: $context->scope->scopeId,
            bindingGeneration: 1,
            accountIncarnation: $context->tenantId,
            restoreEpoch: $eventEpoch,
            principalKind: 'service',
            principalId: self::CONSUMER_NAME,
        );

        $envelope = new MessageEnvelope(
            messageId: $event->eventId,
            source: 'urn:flex:publication',
            name: PublicationReleased::CONTRACT_NAME,
            contractVersion: PublicationReleased::CONTRACT_VERSION,
            occurredAt: new DateTimeImmutable($event->createdAtRaw),
            scope: $dataScope,
            payload: new MessagePayload($payload),
            piiClass: PiiClass::None,
            subject: new RecordRef(entity: 'cms.site', id: $context->scope->scopeId),
            correlationId: $event->eventId,
        );

        $this->warmer->handle($context, null, $envelope);
    }
}
