<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Writer;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Kernel\Events\EventEnvelope;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Kernel\Json\JcsDigest;
use FlexCMS\Outbox\Contracts\OutboxPublishReceipt;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * Atomically persists validated outbox envelopes inside the caller's write transaction
 * via the configured schema’s SECURITY DEFINER publication API.
 */
final readonly class OutboxWriter
{
    private const string IDENTIFIER_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/';

    private const string CONSUMER_PATTERN = '/\A[A-Za-z0-9:._-]{1,128}\z/';

    private JcsCanonicalizer $jcs;

    public function __construct(
        private string $schema = 'integration',
        private bool $rejectFloats = false,
        ?JcsCanonicalizer $jcs = null,
    ) {
        if (preg_match(self::IDENTIFIER_PATTERN, $this->schema) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid outbox schema "%s".', $this->schema));
        }

        $this->jcs = $jcs ?? new JcsCanonicalizer;
    }

    /**
     * Canonicalizes the payload per RFC 8785 JCS and computes its `jcs-sha256-v1:` digest.
     *
     * @param  array<string, mixed>  $payload
     * @return array{canonical: string, digest: string}
     */
    public function canonicalizePayload(array $payload): array
    {
        $raw = json_encode(
            $payload === [] ? (object) [] : $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
        $canonical = $this->jcs->canonicalize($raw, $this->rejectFloats);

        return [
            'canonical' => $canonical,
            'digest' => JcsDigest::ofCanonical($canonical)->value,
        ];
    }

    /**
     * Builds a validated EventEnvelope with RFC 8785 JCS SHA-256 digest computed automatically.
     *
     * @param  array<string, mixed>  $payload
     */
    public function buildEnvelope(
        string $eventId,
        string $eventType,
        string $producerCell,
        string $routingScope,
        string $accountId,
        ?string $scopeId,
        string $originScopeType,
        string $originScopeId,
        string $actorType,
        ?string $actorId,
        ?string $activeRoleId,
        string $orderingKey,
        int $orderingSeq,
        int $revision,
        ?string $traceparent,
        array $payload,
        int $schemaVersion = 1,
        ?DateTimeImmutable $occurredAt = null,
        ?string $causationId = null,
        ?string $correlationId = null,
    ): EventEnvelope {
        $jcs = $this->canonicalizePayload($payload);

        return new EventEnvelope(
            eventId: $eventId,
            eventType: $eventType,
            schemaVersion: $schemaVersion,
            occurredAt: ($occurredAt ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC')),
            producerCell: $producerCell,
            routingScope: $routingScope,
            accountId: $accountId,
            scopeId: $scopeId,
            originScopeType: $originScopeType,
            originScopeId: $originScopeId,
            actorType: $actorType,
            actorId: $actorId,
            activeRoleId: $activeRoleId,
            orderingKey: $orderingKey,
            orderingSeq: $orderingSeq,
            revision: $revision,
            payloadSha256: $jcs['digest'],
            traceparent: $traceparent,
            causationId: $causationId,
            correlationId: $correlationId,
            payload: $payload,
        );
    }

    /**
     * Persists an event into `<schema>.events` (and optional `<schema>.deliveries` rows)
     * strictly within an active database transaction.
     *
     * With assignOrderingSequence, the host’s publish_ordered_event_v1 assigns the persisted key and sequence for this aggregate and event kind.
     *
     * @param  list<string>  $consumers
     * @param  array<string, mixed>  $headers
     */
    public function write(
        ConnectionInterface $db,
        EventEnvelope $envelope,
        array $consumers = [],
        array $headers = [],
        bool $assignOrderingSequence = false,
    ): OutboxPublishReceipt {
        if ($db->transactionLevel() <= 0) {
            throw new OutboxTransactionRequiredException(
                'OutboxWriter::write() must execute inside an active database transaction.'
            );
        }

        $jcs = $this->canonicalizePayload($envelope->payload);
        if (! hash_equals($jcs['digest'], $envelope->payloadSha256)) {
            throw new OutboxEnvelopeMismatchException(sprintf(
                'EventEnvelope payload_sha256 mismatch for event "%s": expected "%s", got "%s".',
                $envelope->eventId,
                $jcs['digest'],
                $envelope->payloadSha256,
            ));
        }

        $normalizedConsumers = [];
        foreach ($consumers as $consumer) {
            if (preg_match(self::CONSUMER_PATTERN, $consumer) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid outbox consumer name "%s".', $consumer));
            }
            $normalizedConsumers[$consumer] = true;
        }
        $uniqueConsumers = array_keys($normalizedConsumers);
        $pgConsumers = $uniqueConsumers === [] ? null : '{'.implode(',', $uniqueConsumers).'}';

        $headersJson = json_encode(
            $headers === [] ? (object) [] : $headers,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        $occurredAtUtc = $envelope->occurredAt->setTimezone(new DateTimeZone('UTC'));
        $occurredAtSql = $occurredAtUtc->format('Y-m-d\TH:i:s.uP');
        $occurredAtMs = ((int) $occurredAtUtc->format('U')) * 1000 + intdiv((int) $occurredAtUtc->format('u'), 1000);

        $qSchema = '"'.$this->schema.'"';
        $routine = $assignOrderingSequence ? 'publish_ordered_event_v1' : 'publish_event_v1';
        $row = $db->selectOne(
            <<<SQL
            SELECT {$qSchema}.{$routine}(
                CAST(? AS uuid),
                CAST(? AS text),
                CAST(? AS text),
                CAST(? AS text),
                CAST(? AS text),
                CAST(? AS bigint),
                CAST(? AS uuid),
                CAST(? AS uuid),
                CAST(? AS text),
                CAST(? AS text),
                CAST(? AS text),
                CAST(? AS uuid),
                CAST(? AS uuid),
                CAST(? AS bigint),
                CAST(? AS jsonb),
                CAST(? AS varchar(96)),
                CAST(? AS varchar(128)),
                CAST(? AS uuid),
                CAST(? AS uuid),
                CAST(? AS timestamptz(6)),
                CAST(? AS jsonb),
                CAST(? AS text[]),
                CAST(? AS integer)
            ) AS created_at
            SQL,
            [
                $envelope->eventId,
                $envelope->producerCell,
                $envelope->routingScope,
                $envelope->eventType,
                $envelope->orderingKey,
                $assignOrderingSequence ? null : $envelope->orderingSeq,
                $envelope->accountId,
                $envelope->scopeId,
                $envelope->originScopeType,
                $envelope->originScopeId,
                $envelope->actorType,
                $envelope->actorId,
                $envelope->activeRoleId,
                $envelope->revision,
                $jcs['canonical'],
                $envelope->payloadSha256,
                $envelope->traceparent,
                $envelope->causationId,
                $envelope->correlationId,
                $occurredAtSql,
                $headersJson,
                $pgConsumers,
                $envelope->schemaVersion,
            ],
            false,
        );

        $createdAtRaw = match (true) {
            is_array($row) => $row['created_at'] ?? null,
            $row instanceof stdClass => $row->created_at ?? null,
            default => null,
        };
        if (! is_string($createdAtRaw) || $createdAtRaw === '') {
            throw new LogicException(sprintf('Outbox %s did not return created_at for event "%s".', $routine, $envelope->eventId));
        }

        return new OutboxPublishReceipt(
            eventId: $envelope->eventId,
            createdAtRaw: $createdAtRaw,
            occurredAtMs: $occurredAtMs,
            signaled: false,
            consumers: $uniqueConsumers,
        );
    }
}
