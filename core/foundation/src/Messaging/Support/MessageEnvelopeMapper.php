<?php

declare(strict_types=1);

namespace Flex\Foundation\Messaging\Support;

use DateTimeImmutable;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Data\Contracts\DataScopeCodec;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Foundation\Messaging\Data\MessageEnvelope;
use Flex\Foundation\Messaging\Data\MessagePayload;
use Flex\Foundation\Messaging\Enums\PiiClass;
use Flex\Foundation\Messaging\Exceptions\InvalidMessage;
use Flex\Foundation\Messaging\Internal\JsonCloudEventCodec;
use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Json\JcsDigest;
use Flex\Outbox\Classic\ClassicOutboxEvent;
use Illuminate\Support\Str;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Projects legacy Flex Messaging envelopes onto canonical {@see EventEnvelope}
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

    public static function eventVersion(ClassicOutboxEvent $event): int
    {
        $eventVer = $event->payload['_eventVersion'] ?? null;
        if (array_key_exists('_eventVersion', $event->payload) && (! is_int($eventVer) || $eventVer < 1)) {
            throw InvalidMessage::identity('outbox _eventVersion');
        }

        if (array_key_exists('_messaging', $event->payload) && ! is_array($event->payload['_messaging'])) {
            throw InvalidMessage::identity('outbox _messaging');
        }

        $meta = $event->payload['_messaging'] ?? null;
        $metaVer = null;
        if (is_array($meta) && array_key_exists('contract_version', $meta)) {
            $metaVer = $meta['contract_version'];
            if (! is_int($metaVer) || $metaVer < 1) {
                throw InvalidMessage::identity('outbox contract_version');
            }
        }

        if ($eventVer !== null && $metaVer !== null && $eventVer !== $metaVer) {
            throw InvalidMessage::identity('conflicting outbox contract version');
        }

        return $metaVer ?? $eventVer ?? 1;
    }

    public static function fromOutboxEvent(
        ExecutionContext $context,
        ClassicOutboxEvent $event,
        DataScopeCodec $scopes,
        string $defaultPrincipalId,
        ?DataScope $resolvedScope = null,
    ): MessageEnvelope {
        $contractVersion = self::eventVersion($event);
        $payload = $event->payload;
        $meta = $payload['_messaging'] ?? [];
        assert(is_array($meta));
        unset($payload['_messaging'], $payload['_context'], $payload['_eventVersion']);

        $messageId = array_key_exists('message_id', $meta)
            ? (is_string($meta['message_id']) && $meta['message_id'] !== '' ? $meta['message_id'] : throw InvalidMessage::identity('CloudEvent message_id'))
            : $event->eventId;

        $source = array_key_exists('source', $meta)
            ? (is_string($meta['source']) && $meta['source'] !== '' ? $meta['source'] : throw InvalidMessage::identity('CloudEvent source'))
            : 'urn:flexcms:outbox';

        if (array_key_exists('pii_class', $meta)) {
            $piiRaw = $meta['pii_class'];
            $piiClass = is_string($piiRaw) ? PiiClass::tryFrom($piiRaw) : null;
            if (! $piiClass instanceof PiiClass) {
                throw InvalidMessage::identity('CloudEvent pii_class');
            }
        } else {
            $piiClass = PiiClass::None;
        }

        if (array_key_exists('metadata', $meta)) {
            if (! is_array($meta['metadata'])) {
                throw InvalidMessage::identity('CloudEvent trace metadata');
            }
            JsonCloudEventCodec::assertMetadata($meta['metadata']);
            /** @var array<string, scalar|null> $metadata */
            $metadata = $meta['metadata'];
        } else {
            $metadata = [];
        }

        if (array_key_exists('scope', $meta)) {
            if (! is_array($meta['scope'])) {
                throw InvalidMessage::identity('CloudEvent scope');
            }
            /** @var array<string, scalar|null> $encodedScope */
            $encodedScope = $meta['scope'];
            $scope = $scopes->decode($encodedScope);
        } elseif ($resolvedScope instanceof DataScope) {
            $scope = $resolvedScope;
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
                principalId: $defaultPrincipalId,
            );
        }

        if (array_key_exists('occurred_at', $meta)) {
            if (! is_string($meta['occurred_at'])) {
                throw InvalidMessage::identity('CloudEvent time');
            }
            $occurredAt = JsonCloudEventCodec::parseTime($meta['occurred_at']);
        } else {
            $occurredAt = new DateTimeImmutable($event->createdAtRaw);
        }

        $correlationId = array_key_exists('correlation_id', $meta)
            ? (is_string($meta['correlation_id']) && $meta['correlation_id'] !== '' ? $meta['correlation_id'] : throw InvalidMessage::identity('CloudEvent correlation_id'))
            : $event->eventId;

        $causationId = null;
        if (array_key_exists('causation_id', $meta) && $meta['causation_id'] !== null) {
            if (! is_string($meta['causation_id']) || $meta['causation_id'] === '') {
                throw InvalidMessage::identity('CloudEvent causation_id');
            }
            $causationId = $meta['causation_id'];
        }

        $seal = null;
        if (array_key_exists('seal', $meta) && $meta['seal'] !== null) {
            if (! is_string($meta['seal']) || $meta['seal'] === '') {
                throw InvalidMessage::identity('CloudEvent seal');
            }
            $seal = $meta['seal'];
        }

        if (array_key_exists('subject', $meta)) {
            if (! is_array($meta['subject'])) {
                throw InvalidMessage::identity('CloudEvent subject');
            }
            $subject = JsonCloudEventCodec::subject(json_encode($meta['subject'], JSON_THROW_ON_ERROR));
        } else {
            $subject = new EntityHandle($event->scopeType);
        }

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

        $logicalScopeId = $message->scope->workspaceId !== null && $message->scope->workspaceId !== ''
            ? $message->scope->workspaceId
            : $message->scope->bindingId;

        return new EventEnvelope(
            eventId: self::toEventId($message->messageId),
            eventType: $message->name,
            schemaVersion: $message->contractVersion,
            occurredAt: $message->occurredAt,
            producerCell: 'flexcms.core',
            routingScope: 'intra_account',
            accountId: self::toAccountUuid($message->scope->accountId),
            scopeId: $logicalScopeId,
            originScopeType: $message->scope->workspaceId !== null ? 'workspace' : 'account',
            originScopeId: $logicalScopeId,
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
