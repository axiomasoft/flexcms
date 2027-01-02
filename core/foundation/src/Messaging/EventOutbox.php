<?php

declare(strict_types=1);

namespace Flex\Foundation\Messaging;

use DateTimeImmutable;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Json\JcsDigest;
use Flex\Outbox\Contracts\EventPublisherInterface;
use Flex\Outbox\Contracts\OutboxPublishReceipt;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Psr\Clock\ClockInterface;

/**
 * Stores a module event in the transaction of the change. Consumers receive it after the commit:
 *
 *     $this->events->publish($connection, $scope, new SubmissionReceived(...));
 */
#[Spi(kind: SpiKind::Call, since: '2.0')]
final readonly class EventOutbox
{
    public function __construct(
        private EventPublisherInterface $publisher,
        private ClockInterface $clock,
    ) {}

    /**
     * @param  ConnectionInterface  $connection  The connection of the change, inside its transaction.
     * @param  object  $event  An object of a class with {@see StoredEvent}.
     * @param  string|null  $eventId  A UUID of the change when it has one. A consumer uses it to recognize a repeat.
     * @param  string|null  $stream  Events of one stream are delivered in order, and a failed one holds the next.
     *                               Without a stream the event waits for nothing.
     * @param  int  $revision  The revision of the changed record, when it has one.
     */
    public function publish(
        ConnectionInterface $connection,
        ExecutionContext $scope,
        object $event,
        ?string $eventId = null,
        ?string $stream = null,
        int $revision = 0,
        ?string $correlationId = null,
        ?DateTimeImmutable $occurredAt = null,
    ): OutboxPublishReceipt {
        $contract = StoredEvent::of($event::class);
        $eventId ??= (string) Str::uuid7();
        $site = $scope->scope->scopeId;
        // The payload also leaves the process through a broker, so it names the site without the internal context.
        /** @var array<string, mixed> $payload */
        $payload = [
            ...get_object_vars($event),
            'installationId' => $scope->installationId,
            'siteId' => $site,
            'restoreEpoch' => $scope->restoreEpoch,
            '_context' => $scope->toScalarProjection(),
            '_eventVersion' => $contract->version,
        ];
        $canonical = (new JcsCanonicalizer)->canonicalize(json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        ));

        return $this->publisher->publish($connection, new EventEnvelope(
            eventId: $eventId,
            eventType: $contract->name,
            schemaVersion: $contract->version,
            occurredAt: $occurredAt ?? $this->clock->now(),
            producerCell: 'flexcms.'.Str::before($contract->name, '.'),
            routingScope: 'intra_account',
            accountId: $scope->tenantId,
            scopeId: $site,
            originScopeType: $scope->scope->scopeType,
            originScopeId: $site,
            actorType: 'system',
            actorId: null,
            activeRoleId: null,
            orderingKey: $stream ?? "{$contract->name}:{$eventId}",
            orderingSeq: max(1, $revision),
            revision: max(0, $revision),
            payloadSha256: JcsDigest::ofCanonical($canonical)->value,
            traceparent: null,
            causationId: null,
            correlationId: $correlationId ?? $eventId,
            payload: $payload,
        ));
    }
}
