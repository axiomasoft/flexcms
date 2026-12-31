<?php

declare(strict_types=1);

namespace Flex\Foundation\Messaging\Internal;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Data\Contracts\DataScopeCodec;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Foundation\Messaging\Contracts\OutboxRelay;
use Flex\Foundation\Messaging\Data\LeasedMessage;
use Flex\Foundation\Messaging\Data\MessageEnvelope;
use Flex\Foundation\Messaging\Data\MessagePayload;
use Flex\Foundation\Messaging\Enums\PiiClass;
use Flex\Foundation\Messaging\Exceptions\OutboxLeaseLost;
use Flex\Kernel\Retry\EqualJitterBackoff;
use Flex\Outbox\Classic\ClassicOutboxDriver;
use Flex\Outbox\Classic\ClassicOutboxEvent;
use Flex\Outbox\Classic\ClassicOutboxSchema;
use Illuminate\Database\Connection;
use Override;
use Packman\Attributes\Internal;
use Psr\Clock\ClockInterface;
use Throwable;

#[Internal]
final readonly class SqlOutboxRelay implements OutboxRelay
{
    private ClassicOutboxDriver $driver;

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private DataScopeCodec $scopes,
        private CurrentWorkScope $current,
        private int $leaseSeconds,
        private int $maxAttempts,
        private int $backoffCapSeconds,
        ?ClassicOutboxDriver $driver = null,
    ) {
        $this->driver = $driver ?? new ClassicOutboxDriver(maxAttempts: max(1, $this->maxAttempts));
    }

    /** @return list<LeasedMessage> */
    #[Override]
    public function lease(string $leaseOwner, int $batchSize): array
    {
        $this->driver->reapExpiredLeases($this->connection, $batchSize);
        $events = $this->driver->claimNext($this->connection, $leaseOwner, $batchSize, max(1, $this->leaseSeconds));
        $leaseUntil = $this->clock->now()->add(new DateInterval('PT'.max(1, $this->leaseSeconds).'S'));

        $leased = [];
        foreach ($events as $event) {
            $envelope = $this->envelopeFromClassic($event);
            $leased[] = new LeasedMessage(
                envelope: $envelope,
                rowId: $event->eventId,
                claimToken: $event->eventId,
                leaseOwner: $leaseOwner,
                attempt: $event->attempts,
                leaseUntil: $leaseUntil,
            );
        }

        return $leased;
    }

    public function assertClaim(LeasedMessage $message): void
    {
        $this->current->assert(scope: $message->envelope->scope, connection: $this->connection);

        $exists = $this->connection->table(ClassicOutboxSchema::EVENTS_TABLE)
            ->where('event_id', $message->rowId)
            ->where('status', 'processing')
            ->where('lease_owner', $message->leaseOwner)
            ->where('lease_expires_at', '>', $this->clock->now())
            ->exists();

        if (! $exists) {
            throw OutboxLeaseLost::superseded($message->envelope->messageId);
        }
    }

    public function quarantine(LeasedMessage $message, Throwable $error): void
    {
        $changed = $this->connection->table(ClassicOutboxSchema::EVENTS_TABLE)
            ->where('event_id', $message->rowId)
            ->where('status', 'processing')
            ->where('lease_owner', $message->leaseOwner)
            ->update([
                'status' => 'failed',
                'lease_owner' => null,
                'lease_expires_at' => null,
                'last_error' => substr($error::class, 0, 512),
            ]);

        if ($changed !== 1) {
            throw OutboxLeaseLost::superseded($message->envelope->messageId);
        }
    }

    #[Override]
    public function markPublished(LeasedMessage $message): void
    {
        $this->current->assert(scope: $message->envelope->scope, connection: $this->connection);
        if (! $this->driver->ack($this->connection, $message->rowId, $message->leaseOwner)) {
            throw OutboxLeaseLost::superseded($message->envelope->messageId);
        }
    }

    #[Override]
    public function releaseWithBackoff(LeasedMessage $message, Throwable $error): void
    {
        $capMs = max(2_000, $this->backoffCapSeconds * 1000);
        $delay = EqualJitterBackoff::delaySeconds(max(1, $message->attempt), 2_000, $capMs);
        if (! $this->driver->fail($this->connection, $message->rowId, $message->leaseOwner, get_debug_type($error), $delay)) {
            throw OutboxLeaseLost::superseded($message->envelope->messageId);
        }
    }

    private function envelopeFromClassic(ClassicOutboxEvent $event): MessageEnvelope
    {
        $payload = $event->payload;
        $meta = is_array($payload['_messaging'] ?? null) ? $payload['_messaging'] : [];
        unset($payload['_messaging']);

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
            /** @var array<string, mixed> $encodedScope */
            $encodedScope = $meta['scope'];
            $scope = $this->scopes->decode($encodedScope);
        } else {
            $scope = new DataScope(
                deploymentId: $event->installationId,
                accountId: $event->installationId,
                workspaceId: null,
                bindingId: $event->scopeId,
                bindingGeneration: 1,
                accountIncarnation: $event->installationId,
                restoreEpoch: str_repeat('0', 64),
                principalKind: 'service',
                principalId: 'outbox-relay',
            );
        }

        $occurredAt = is_string($meta['occurred_at'] ?? null) && $meta['occurred_at'] !== ''
            ? $this->date($meta['occurred_at'])
            : $this->date($event->createdAtRaw);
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

        return new MessageEnvelope(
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
        );
    }

    private function date(mixed $value): DateTimeImmutable
    {
        assert(is_scalar($value) || $value === null || $value instanceof DateTimeInterface);

        return $value instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($value)
            : new DateTimeImmutable((string) $value);
    }
}
