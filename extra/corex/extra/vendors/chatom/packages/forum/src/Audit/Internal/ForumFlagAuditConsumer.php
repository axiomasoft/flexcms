<?php

declare(strict_types=1);

namespace Chatom\Forum\Audit\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\AuditIntents;
use Chatom\Audit\Data\AuditId;
use Chatom\Audit\Data\AuditIntent;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Events\EventId;
use Chatom\Outbox\Contracts\RestrictedOutboxConsumer;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Space;
use DateTimeImmutable;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/** Historical moderation audit, captured during the original flag event transaction. Never an outbound subscriber. */
#[Internal]
final readonly class ForumFlagAuditConsumer implements RestrictedOutboxConsumer
{
    public function __construct(private AuditIntents $audits, private TenantContext $tenants) {}

    public function key(): string
    {
        return 'chatom.forum.flag-audit';
    }

    public function families(): array
    {
        return ['chatom.forum.flag.created', 'chatom.forum.flag.resolved'];
    }

    public function consume(Space $space, OutboxRecord $record): bool
    {
        if (! in_array($record->event, $this->families(), true) || ! $this->audits->enabled()) {
            return false;
        }
        $meta = $record->payload['__integration'] ?? [];
        $envelope = $record->payload['envelope'] ?? [];

        if (! is_array($meta) || ! is_array($envelope)) {
            throw new InvalidArgumentException('FORUM_FLAG_AUDIT_SCOPE_INVALID');
        }
        $actor = $meta['actor'] ?? null;

        if (! is_array($actor) || ! is_string($actor['type'] ?? null) || $actor['type'] === ''
            || ! is_string($actor['id'] ?? null) || $actor['id'] === '') {
            throw new InvalidArgumentException('FORUM_FLAG_AUDIT_ACTOR_REQUIRED');
        }

        if (($meta['family'] ?? null) !== $record->event || ($meta['policy'] ?? null) !== 'channel-moderators-v1'
            || ($meta['space'] ?? null) !== $space->getId() || ($meta['tenant'] ?? null) !== $this->tenants->current()?->value
            || ($envelope['id'] ?? null) !== $record->eventId || ! is_string($envelope['time'] ?? null)) {
            throw new InvalidArgumentException('FORUM_FLAG_AUDIT_SCOPE_INVALID');
        }
        $data = $envelope['data'] ?? [];

        if (! is_array($data)) {
            throw new InvalidArgumentException('FORUM_FLAG_AUDIT_DATA_INVALID');
        }
        $target = [];
        foreach (['flag_id', 'topic_id', 'message_id', 'status'] as $field) {
            if (! is_string($data[$field] ?? null) || $data[$field] === '') {
                throw new InvalidArgumentException('FORUM_FLAG_AUDIT_DATA_INVALID');
            }
            $target[$field] = $data[$field];
        }

        if (isset($data['reopened'])) {
            if (! is_bool($data['reopened'])) {
                throw new InvalidArgumentException('FORUM_FLAG_AUDIT_DATA_INVALID');
            }
            $target['reopened'] = $data['reopened'];
        }
        $outcome = $record->event === 'chatom.forum.flag.resolved' ? 'resolved' : 'created';
        $this->audits->record(new AuditIntent(
            AuditId::derive($this->tenants->current(), $space->spaceId(), $record->eventId, $this->key()),
            $space->spaceId(), AuditAction::Moderate, ActorRef::of($actor['type'], $actor['id']),
            $target, $outcome, new DateTimeImmutable($envelope['time']),
            eventId: new EventId($record->eventId),
        ));

        return true;
    }
}
