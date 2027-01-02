<?php

declare(strict_types=1);

namespace Flex\Foundation\Messaging\Internal;

use DateTimeImmutable;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Data\Contracts\DataScopeCodec;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Foundation\Messaging\Contracts\DurableMessagePublisher;
use Flex\Foundation\Messaging\Contracts\OutboxEventConsumer;
use Flex\Foundation\Messaging\Data\MessageEnvelope;
use Flex\Foundation\Messaging\Data\MessagePayload;
use Flex\Foundation\Messaging\Enums\PiiClass;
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

        $meta = is_array($payload['_messaging'] ?? null) ? $payload['_messaging'] : [];
        unset($payload['_messaging'], $payload['_context'], $payload['_eventVersion']);

        $messageId = is_string($meta['message_id'] ?? null) ? $meta['message_id'] : $event->eventId;
        $source = is_string($meta['source'] ?? null) ? $meta['source'] : 'urn:flexcms:outbox';
        $piiRaw = is_string($meta['pii_class'] ?? null) ? $meta['pii_class'] : PiiClass::None->value;
        $piiClass = PiiClass::tryFrom($piiRaw) ?? PiiClass::None;
        $contractVersion = is_int($meta['contract_version'] ?? null) ? $meta['contract_version'] : 1;
        $subjectRaw = is_array($meta['subject'] ?? null) ? $meta['subject'] : ['entity' => $event->scopeType];
        /** @var array<string, scalar|null> $metadata */
        $metadata = is_array($meta['metadata'] ?? null) ? $meta['metadata'] : [];
        JsonCloudEventCodec::assertMetadata($metadata);

        if (is_array($meta['scope'] ?? null)) {
            /** @var array<string, scalar|null> $encodedScope */
            $encodedScope = $meta['scope'];
            $scope = $this->scopes->decode($encodedScope);
            if (! hash_equals($context->restoreEpoch, $scope->restoreEpoch)) {
                return;
            }
        } else {
            $scope = new DataScope(
                deploymentId: $context->installationId,
                accountId: $context->tenantId,
                workspaceId: $context->scope->scopeId !== '' ? $context->scope->scopeId : null,
                bindingId: $event->scopeId,
                bindingGeneration: 1,
                accountIncarnation: $context->tenantId,
                restoreEpoch: $context->restoreEpoch,
                principalKind: 'service',
                principalId: self::CONSUMER_NAME,
            );
        }

        $occurredAtRaw = is_string($meta['occurred_at'] ?? null) && $meta['occurred_at'] !== ''
            ? $meta['occurred_at']
            : $event->createdAtRaw;
        $occurredAt = new DateTimeImmutable($occurredAtRaw);

        $correlationId = is_string($meta['correlation_id'] ?? null) && $meta['correlation_id'] !== ''
            ? $meta['correlation_id']
            : $event->eventId;
        $causationId = is_string($meta['causation_id'] ?? null) && $meta['causation_id'] !== ''
            ? $meta['causation_id']
            : null;
        $seal = is_string($meta['seal'] ?? null) && $meta['seal'] !== ''
            ? $meta['seal']
            : null;

        $subject = isset($subjectRaw['entity']) && is_string($subjectRaw['entity'])
            ? JsonCloudEventCodec::subject(json_encode($subjectRaw, JSON_THROW_ON_ERROR))
            : new EntityHandle($event->scopeType);

        $this->publisher->publish(new MessageEnvelope(
            messageId: $messageId,
            source: $source,
            name: $event->eventType,
            contractVersion: $contractVersion,
            occurredAt: $occurredAt,
            scope: $scope,
            payload: new MessagePayload($payload),
            piiClass: $piiClass,
            subject: $subject,
            correlationId: $correlationId,
            causationId: $causationId,
            metadata: $metadata,
            seal: $seal,
        ));
    }
}
