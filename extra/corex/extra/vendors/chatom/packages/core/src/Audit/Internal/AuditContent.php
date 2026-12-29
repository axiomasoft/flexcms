<?php

declare(strict_types=1);

namespace Chatom\Audit\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\Data\AuditIntent;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Outbox\Internal\DeliveryJson;
use Chatom\Support\Internal\Values;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/** One canonical capture before persistence; delivery decodes the saved record without re-sanitizing it. */
#[Internal]
final class AuditContent
{
    public static function capture(AuditIntent $intent): AuditRecord
    {
        if ($intent->outcome === '' || strlen($intent->outcome) > 32
            || ($intent->correlationId !== null && strlen($intent->correlationId) > 64)) {
            throw new InvalidArgumentException('AUDIT_METADATA_INVALID');
        }
        $time = $intent->occurredAt->setTimezone(new DateTimeZone('UTC'));

        return new AuditRecord($intent->action, $intent->actor, DatabaseAuditRecorder::target($intent->target),
            $intent->outcome, $time->setTime((int) $time->format('H'), (int) $time->format('i'), (int) $time->format('s')),
            $intent->correlationId, $intent->id->value);
    }

    public static function hash(AuditRecord $record): string
    {
        return hash('sha256', DeliveryJson::encode($record->toArray()));
    }

    /** @param array<string, mixed> $data */
    public static function decode(array $data): AuditRecord
    {
        $target = [];
        foreach (Values::record($data['target'] ?? null) as $key => $value) {
            if (! is_scalar($value) && $value !== null) {
                throw new InvalidArgumentException('AUDIT_TARGET_INVALID');
            }
            $target[$key] = $value;
        }

        return new AuditRecord(AuditAction::from(Values::string($data['action'] ?? null)),
            ActorRef::of(Values::string($data['actor_type'] ?? null), Values::string($data['actor_id'] ?? null)),
            $target, Values::string($data['outcome'] ?? null),
            new DateTimeImmutable(Values::string($data['occurred_at'] ?? null)),
            isset($data['correlation_id']) ? Values::string($data['correlation_id']) : null, Values::string($data['id'] ?? null));
    }
}
