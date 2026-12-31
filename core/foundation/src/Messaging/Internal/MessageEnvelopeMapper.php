<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Messaging\Internal;

use FlexCMS\Foundation\Messaging\Data\MessageEnvelope;
use FlexCMS\Kernel\Events\EventEnvelope;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Kernel\Json\JcsDigest;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;

/**
 * Projects legacy CoreX Messaging envelopes onto canonical {@see EventEnvelope}
 * instances backed by `core/outbox` (`sys_outbox_events` / `sys_outbox_receipts`).
 */
#[Internal]
final class MessageEnvelopeMapper
{
    private const string NAMESPACE_UUID = '6ba7b810-9dad-11d1-80b4-00c04fd430c8';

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

    public static function toEventEnvelope(MessageEnvelope $message): EventEnvelope
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($message->payload->encode(), true, flags: JSON_THROW_ON_ERROR);
        $payload = $decoded;
        $payload['_messaging'] = [
            'message_id' => $message->messageId,
            'source' => $message->source,
            'contract_version' => $message->contractVersion,
            'pii_class' => $message->piiClass->value,
            'subject' => $message->subjectData(),
            'metadata' => $message->metadata,
        ];

        $jcs = new JcsCanonicalizer;
        $raw = json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
        $canonical = $jcs->canonicalize($raw);
        $digest = JcsDigest::ofCanonical($canonical)->value;

        $subject = $message->subjectData();
        $orderingKey = substr($subject['entity'].':'.($subject['id'] ?? $message->scope->bindingId), 0, 128);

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
            traceparent: null,
            causationId: $message->causationId,
            correlationId: $message->correlationId,
            payload: $payload,
        );
    }
}
