<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Internal;

use FlexCMS\CustomFields\Schemas\Contracts\SchemaFacts;
use FlexCMS\CustomFields\Schemas\Events\FieldSchemaChanged;
use FlexCMS\CustomFields\Schemas\Events\FieldSchemaChangeRequested;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\EntityHandle;
use FlexCMS\Foundation\Messaging\Internal\MessageEnvelopeMapper;
use FlexCMS\Outbox\Contracts\EventPublisherInterface;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Psr\Clock\ClockInterface;

#[Internal]
final readonly class OutboxSchemaFacts implements SchemaFacts
{
    public function __construct(private EventPublisherInterface $eventPublisher, private ClockInterface $clock) {}

    public function requested(ConnectionInterface $db, DataScope $scope, EntityHandle $entity, string $plan, string $digest, string $messageId, ?string $causationId = null): void
    {
        $event = new FieldSchemaChangeRequested(scope: $scope, subject: $entity, plan: $plan, digest: $digest);
        $message = $event->envelope(messageId: $messageId, occurredAt: $this->clock->now(), correlationId: $plan, causationId: $causationId ?? $plan);
        $this->eventPublisher->publish($db, MessageEnvelopeMapper::toEventEnvelope($message));
    }

    public function changed(ConnectionInterface $db, DataScope $scope, EntityHandle $entity, string $base, string $target, string $mappingDigest, string $messageId, ?string $causationId = null, ?string $correlationId = null): void
    {
        $event = new FieldSchemaChanged(scope: $scope, subject: $entity, base: $base, target: $target, mappingDigest: $mappingDigest);
        $cause = $causationId ?? throw new InvalidArgumentException('Schema switch requires the admitted operation identity.');
        $message = $event->envelope(messageId: $messageId, occurredAt: $this->clock->now(), correlationId: $correlationId ?? $cause, causationId: $cause);
        $this->eventPublisher->publish($db, MessageEnvelopeMapper::toEventEnvelope($message));
    }
}
