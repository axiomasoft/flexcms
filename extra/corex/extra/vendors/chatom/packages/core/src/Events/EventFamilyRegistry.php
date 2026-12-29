<?php

declare(strict_types=1);

namespace Chatom\Events;

use Chatom\Events\Enums\EventAudience;
use Chatom\Events\Enums\EventKind;
use Chatom\Events\Exceptions\UnknownEventException;
use Chatom\Outbox\Enums\OutboxEvent;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * One row per event family; wire keys remain stable across delivery transports.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class EventFamilyRegistry
{
    /** Data keys that are private to one reader on every core fact: the viewer projections carry them, a shared copy never. */
    private const array VIEWER_FIELDS = ['unread_count', 'viewer_state', 'notifications', 'muted_until', 'last_read_at', 'last_read_position', 'viewer'];

    /** @var array<string, EventFamily> */
    private array $byWire;

    /** @var array<string, EventFamily> */
    private array $byFamily;

    /** @param list<EventFamily> $families */
    public function __construct(array $families)
    {
        $byWire = [];
        $byFamily = [];
        foreach ($families as $family) {
            $byWire[$family->wireKey] = $family;
            $byFamily[$family->family] = $family;
        }
        $this->byWire = $byWire;
        $this->byFamily = $byFamily;
    }

    /** @return list<EventFamily> */
    public function all(): array
    {
        return array_values($this->byFamily);
    }

    public function findWire(string $wireKey): ?EventFamily
    {
        return $this->byWire[$wireKey] ?? null;
    }

    public function requireWire(string $wireKey): EventFamily
    {
        return $this->findWire($wireKey) ?? throw UnknownEventException::forWireKey($wireKey);
    }

    public function findFamily(string $family): ?EventFamily
    {
        return $this->byFamily[$family] ?? null;
    }

    /** Additive unknown keys are ignored. A known key with a foreign shape fails closed. */
    public function unknownDisposition(string $wireKey): string
    {
        return $this->findWire($wireKey) instanceof EventFamily ? 'fail_closed' : 'ignore';
    }

    public static function withDefaults(): self
    {
        return new self([
            self::fact('message.sent', OutboxEvent::MessageCreated->value, 'message', 'snapshot'),
            self::fact('message.edited', OutboxEvent::MessageUpdated->value, 'message', 'snapshot'),
            self::fact('message.deleted', OutboxEvent::MessageDeleted->value, 'message', 'snapshot'),
            self::fact('channel.created', OutboxEvent::ChannelCreated->value, 'channel', 'snapshot'),
            self::fact('channel.updated', OutboxEvent::ChannelUpdated->value, 'channel', 'snapshot'),
            self::fact('channel.archived', OutboxEvent::ChannelArchived->value, 'channel', 'snapshot'),
            self::fact('member.added', OutboxEvent::MemberAdded->value, 'membership', 'snapshot'),
            self::fact('member.removed', OutboxEvent::MemberRemoved->value, 'membership', 'snapshot'),
            self::fact('member.role_changed', OutboxEvent::MemberRoleChanged->value, 'membership', 'snapshot'),
            self::fact('messages.read', OutboxEvent::MessageRead->value, 'read_mark', 'snapshot'),
            self::fact('reaction.added', OutboxEvent::ReactionAdded->value, 'reaction', 'snapshot'),
            self::fact('reaction.removed', OutboxEvent::ReactionRemoved->value, 'reaction', 'snapshot'),
            self::fact('message.pinned', OutboxEvent::MessagePinned->value, 'pin', 'snapshot'),
            self::fact('message.unpinned', OutboxEvent::MessageUnpinned->value, 'pin', 'snapshot'),
            self::fact('extension.updated', OutboxEvent::ExtensionUpdated->value, 'extension', 'snapshot'),
            self::fact('message.hidden', OutboxEvent::MessageHidden->value, 'message', 'snapshot'),
            self::fact('message.restored', OutboxEvent::MessageRestored->value, 'message', 'snapshot'),
            new EventFamily(
                family: 'viewer.read',
                wireKey: 'viewer.read',
                kind: EventKind::ViewerProjection,
                audience: EventAudience::Viewer,
                schema: 'viewer.read',
                revisionScope: 'read_mark',
                recovery: 'snapshot',
            ),
            new EventFamily(
                family: 'viewer.extension_state',
                wireKey: 'viewer.extension_state',
                kind: EventKind::ViewerProjection,
                audience: EventAudience::Viewer,
                schema: 'viewer.extension_state',
                revisionScope: 'extension',
                recovery: 'snapshot',
            ),
            new EventFamily(
                family: 'presence.changed',
                wireKey: 'presence.changed',
                kind: EventKind::Ephemeral,
                audience: EventAudience::Presence,
                schema: 'presence.changed',
                revisionScope: 'none',
                recovery: 'none',
            ),
            new EventFamily(
                family: 'typing.started',
                wireKey: 'typing.started',
                kind: EventKind::Ephemeral,
                audience: EventAudience::Presence,
                schema: 'typing.started',
                revisionScope: 'none',
                recovery: 'none',
            ),
            new EventFamily(
                family: 'typing.stopped',
                wireKey: 'typing.stopped',
                kind: EventKind::Ephemeral,
                audience: EventAudience::Presence,
                schema: 'typing.stopped',
                revisionScope: 'none',
                recovery: 'none',
            ),
        ]);

    }

    private static function fact(string $family, string $wireKey, string $scope, string $recovery): EventFamily
    {
        return new EventFamily(
            family: $family,
            wireKey: $wireKey,
            kind: EventKind::DomainFact,
            audience: EventAudience::Shared,
            schema: $wireKey,
            revisionScope: $scope,
            recovery: $recovery,
            viewerFields: self::VIEWER_FIELDS,
        );
    }
}
