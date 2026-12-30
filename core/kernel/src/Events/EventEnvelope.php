<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Events;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Immutable outbox-ready event envelope enforcing provenance, actor-type anonymity rules,
 * and canonical digest shape across intra-account and cross-plane contours.
 */
final readonly class EventEnvelope
{
    private const string EVENT_TYPE_PATTERN = '/\A[a-z][a-z0-9_]*\.[a-z][a-z0-9_.]*\z/D';

    private const string PAYLOAD_DIGEST_PATTERN = '/\Ajcs-sha256-v1:[0-9a-f]{64}\z/D';

    private const string TRACEPARENT_PATTERN = '/\A00-[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{2}\z/D';

    private const array ROUTING_SCOPES = ['intra_account', 'cross_plane'];

    private const array ACTOR_TYPES = ['human', 'system', 'ai_agent', 'anonymous'];

    private const array RESERVED_KEYS = [
        'event_id', 'event_type', 'schema_version', 'occurred_at', 'producer_cell',
        'routing_scope', 'account_id', 'origin_scope_type', 'origin_scope_id',
        'actor_type', 'actor_id', 'active_role_id', 'ordering_key', 'ordering_seq',
        'revision', 'payload_sha256', 'traceparent', 'causation_id', 'correlation_id', 'payload',
    ];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $eventId,
        public string $eventType,
        public int $schemaVersion,
        public DateTimeImmutable $occurredAt,
        public string $producerCell,
        public string $routingScope,
        public string $accountId,
        public ?string $scopeId,
        public string $originScopeType,
        public string $originScopeId,
        public string $actorType,
        public ?string $actorId,
        public ?string $activeRoleId,
        public string $orderingKey,
        public int $orderingSeq,
        public int $revision,
        public string $payloadSha256,
        public ?string $traceparent,
        public ?string $causationId,
        public ?string $correlationId,
        public array $payload,
    ) {
        if ($this->eventId === '' || strlen($this->eventType) < 3 || strlen($this->eventType) > 128
            || preg_match(self::EVENT_TYPE_PATTERN, $this->eventType) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid eventType "%s".', $this->eventType));
        }

        if ($this->schemaVersion < 1) {
            throw new InvalidArgumentException('EventEnvelope schemaVersion must be >= 1.');
        }

        if ($this->producerCell === '' || $this->accountId === '' || $this->originScopeType === '' || $this->originScopeId === '') {
            throw new InvalidArgumentException('EventEnvelope provenance fields must be non-empty.');
        }

        if (! in_array($this->routingScope, self::ROUTING_SCOPES, true)) {
            throw new InvalidArgumentException(sprintf('Invalid routingScope "%s".', $this->routingScope));
        }

        if (! in_array($this->actorType, self::ACTOR_TYPES, true)) {
            throw new InvalidArgumentException(sprintf('Invalid actorType "%s".', $this->actorType));
        }

        if ($this->orderingKey === '' || strlen($this->orderingKey) > 191 || $this->orderingSeq < 1 || $this->revision < 0) {
            throw new InvalidArgumentException('Invalid EventEnvelope orderingKey, orderingSeq, or revision.');
        }

        if (preg_match(self::PAYLOAD_DIGEST_PATTERN, $this->payloadSha256) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid payloadSha256 digest "%s".', $this->payloadSha256));
        }

        if ($this->traceparent !== null && preg_match(self::TRACEPARENT_PATTERN, $this->traceparent) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid traceparent "%s".', $this->traceparent));
        }

        if ($this->actorType === 'anonymous') {
            if ($this->actorId !== null || $this->activeRoleId !== null || $this->traceparent !== null
                || $this->causationId !== null || $this->correlationId !== null) {
                throw new InvalidArgumentException('Anonymous EventEnvelope must null actorId, activeRoleId, traceparent, causationId, and correlationId.');
            }
        } elseif ($this->actorType === 'system') {
            if ($this->actorId !== null || $this->activeRoleId !== null) {
                throw new InvalidArgumentException('System EventEnvelope must null actorId and activeRoleId.');
            }
        } else {
            if ($this->actorId === null || $this->traceparent === null) {
                throw new InvalidArgumentException('Human/AI EventEnvelope requires non-null actorId and traceparent.');
            }
            if ($this->routingScope === 'intra_account' && $this->activeRoleId === null) {
                throw new InvalidArgumentException('Intra-account human/AI EventEnvelope requires non-null activeRoleId.');
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(string $scopeKey = 'scope_id'): array
    {
        self::assertScopeKeyAvailable($scopeKey);

        return [
            'event_id' => $this->eventId,
            'event_type' => $this->eventType,
            'schema_version' => $this->schemaVersion,
            'occurred_at' => $this->occurredAt->format(DateTimeInterface::RFC3339_EXTENDED),
            'producer_cell' => $this->producerCell,
            'routing_scope' => $this->routingScope,
            'account_id' => $this->accountId,
            $scopeKey => $this->scopeId,
            'origin_scope_type' => $this->originScopeType,
            'origin_scope_id' => $this->originScopeId,
            'actor_type' => $this->actorType,
            'actor_id' => $this->actorId,
            'active_role_id' => $this->activeRoleId,
            'ordering_key' => $this->orderingKey,
            'ordering_seq' => $this->orderingSeq,
            'revision' => $this->revision,
            'payload_sha256' => $this->payloadSha256,
            'traceparent' => $this->traceparent,
            'causation_id' => $this->causationId,
            'correlation_id' => $this->correlationId,
            'payload' => $this->payload,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $scopeKey = 'scope_id'): self
    {
        self::assertScopeKeyAvailable($scopeKey);

        $occurredRaw = $data['occurred_at'] ?? null;
        if (! is_string($occurredRaw) || $occurredRaw === '') {
            throw new InvalidArgumentException('EventEnvelope requires string occurred_at.');
        }

        $payload = $data['payload'] ?? null;
        if (! is_array($payload)) {
            throw new InvalidArgumentException('EventEnvelope requires array payload.');
        }

        $scopeVal = $data[$scopeKey] ?? ($data['scope_id'] ?? null);

        return new self(
            eventId: self::requireString($data, 'event_id'),
            eventType: self::requireString($data, 'event_type'),
            schemaVersion: self::requireInt($data, 'schema_version'),
            occurredAt: new DateTimeImmutable($occurredRaw),
            producerCell: self::requireString($data, 'producer_cell'),
            routingScope: self::requireString($data, 'routing_scope'),
            accountId: self::requireString($data, 'account_id'),
            scopeId: is_string($scopeVal) ? $scopeVal : null,
            originScopeType: self::requireString($data, 'origin_scope_type'),
            originScopeId: self::requireString($data, 'origin_scope_id'),
            actorType: self::requireString($data, 'actor_type'),
            actorId: isset($data['actor_id']) && is_string($data['actor_id']) ? $data['actor_id'] : null,
            activeRoleId: isset($data['active_role_id']) && is_string($data['active_role_id']) ? $data['active_role_id'] : null,
            orderingKey: self::requireString($data, 'ordering_key'),
            orderingSeq: self::requireInt($data, 'ordering_seq'),
            revision: self::requireInt($data, 'revision'),
            payloadSha256: self::requireString($data, 'payload_sha256'),
            traceparent: isset($data['traceparent']) && is_string($data['traceparent']) ? $data['traceparent'] : null,
            causationId: isset($data['causation_id']) && is_string($data['causation_id']) ? $data['causation_id'] : null,
            correlationId: isset($data['correlation_id']) && is_string($data['correlation_id']) ? $data['correlation_id'] : null,
            payload: $payload,
        );
    }

    private static function assertScopeKeyAvailable(string $scopeKey): void
    {
        if (in_array($scopeKey, self::RESERVED_KEYS, true)) {
            throw new InvalidArgumentException(sprintf('Scope key "%s" is reserved by EventEnvelope.', $scopeKey));
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function requireString(array $data, string $key): string
    {
        $val = $data[$key] ?? null;
        if (! is_string($val)) {
            throw new InvalidArgumentException(sprintf('EventEnvelope field "%s" must be a string.', $key));
        }

        return $val;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function requireInt(array $data, string $key): int
    {
        $val = $data[$key] ?? null;
        if (! is_int($val)) {
            throw new InvalidArgumentException(sprintf('EventEnvelope field "%s" must be an integer.', $key));
        }

        return $val;
    }
}
