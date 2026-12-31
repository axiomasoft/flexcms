<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Messaging\Support;

use FlexCMS\Foundation\Messaging\Data\MessageEnvelope;
use FlexCMS\Kernel\Events\EventEnvelope;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Kernel\Json\JcsDigest;
use Illuminate\Support\Str;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Projects legacy CoreX Messaging envelopes onto canonical {@see EventEnvelope}
 * instances backed by `core/outbox` (`sys_outbox_events` / `sys_outbox_receipts`).
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class MessageEnvelopeMapper
{
    private const string NAMESPACE_UUID = '6ba7b810-9dad-11d1-80b4-00c04fd430c8';

    private const string TRACEPARENT_PATTERN = '/\A00-[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{2}\z/D';

    public static function toEventId(string $messageId): string
    {
        if (Str::isUuid($messageId)) {
            return strtolower($messageId);
        }

        // Deterministic RFC 4122 UUIDv5 derived from the opaque messageId so deduplication is preserved.
        $nsHex = str_replace('-', '', self::NAMESPACE_UUID);
        $nsBytes = hex2bin($nsHex);
        assert(is_string($nsBytes));
        $hash = sha1($nsBytes.$messageId);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            '5'.substr($hash, 13, 3),
            dechex((hexdec(substr($hash, 16, 2)) & 0x3F) | 0x80).substr($hash, 18, 2),
            substr($hash, 20, 12),
        );
    }

    public static function toAccountUuid(string $accountId): string
    {
        if (Str::isUuid($accountId)) {
            return strtolower($accountId);
        }

        return self::toEventId('account:'.$accountId);
    }

    /**
     * @param  array<string, scalar|null>|null  $metadata
     * @param  array<string, scalar|null>|null  $encodedScope
     */
    public static function toEventEnvelope(
        MessageEnvelope $message,
        ?array $metadata = null,
        ?array $encodedScope = null,
        ?string $seal = null,
    ): EventEnvelope {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($message->payload->encode(), true, flags: JSON_THROW_ON_ERROR);
        $effectiveMetadata = $metadata ?? $message->metadata;
        $effectiveSeal = $seal ?? $message->seal;

        $messagingMeta = [
            'message_id' => $message->messageId,
            'source' => $message->source,
            'contract_version' => $message->contractVersion,
            'pii_class' => $message->piiClass->value,
            'subject' => $message->subjectData(),
            'correlation_id' => $message->correlationId,
            'occurred_at' => $message->occurredAt->format('Y-m-d\\TH:i:s.u\\Z'),
            'metadata' => $effectiveMetadata,
        ];
        if ($message->causationId !== null) {
            $messagingMeta['causation_id'] = $message->causationId;
        }
        if ($effectiveSeal !== null) {
            $messagingMeta['seal'] = $effectiveSeal;
        }
        if ($encodedScope !== null) {
            $messagingMeta['scope'] = $encodedScope;
        }

        $payload = $decoded;
        $payload['_messaging'] = $messagingMeta;

        $jcs = new JcsCanonicalizer;
        $raw = json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
        $canonical = $jcs->canonicalize($raw);
        $digest = JcsDigest::ofCanonical($canonical)->value;

        $subject = $message->subjectData();
        $orderingKey = substr($subject['entity'].':'.($subject['id'] ?? $message->scope->bindingId), 0, 128);

        $traceparentCandidate = $effectiveMetadata['traceparent'] ?? null;
        $traceparent = is_string($traceparentCandidate)
            && preg_match(self::TRACEPARENT_PATTERN, $traceparentCandidate) === 1
            ? $traceparentCandidate
            : null;

        return new EventEnvelope(
            eventId: self::toEventId($message->messageId),
            eventType: $message->name,
            schemaVersion: $message->contractVersion,
            occurredAt: $message->occurredAt,
            producerCell: 'flexcms.core',
            routingScope: 'intra_account',
            accountId: self::toAccountUuid($message->scope->accountId),
            scopeId: $message->scope->bindingId,
            originScopeType: $message->scope->workspaceId !== null ? 'workspace' : 'account',
            originScopeId: $message->scope->bindingId,
            actorType: 'system',
            actorId: null,
            activeRoleId: null,
            orderingKey: $orderingKey,
            orderingSeq: 1,
            revision: 0,
            payloadSha256: $digest,
            traceparent: $traceparent,
            causationId: $message->causationId,
            correlationId: $message->correlationId,
            payload: $payload,
        );
    }
}
