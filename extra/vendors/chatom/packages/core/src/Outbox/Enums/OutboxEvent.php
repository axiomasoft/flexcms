<?php

declare(strict_types=1);

namespace Chatom\Outbox\Enums;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Domain events staged for durable consumers. The backing value is the wire
 * name carried in the delivery payload and matched against endpoint subscriptions.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum OutboxEvent: string
{
    case MessageCreated = 'message.created';
    case MessageUpdated = 'message.updated';
    case MessageDeleted = 'message.deleted';
    case ChannelCreated = 'channel.created';
    case ChannelUpdated = 'channel.updated';
    case MemberAdded = 'member.added';
    case MemberRemoved = 'member.removed';
    case ReactionAdded = 'reaction.added';
    case ReactionRemoved = 'reaction.removed';
    case MessageRead = 'message.read';
    case MessagePinned = 'message.pinned';
    case MessageUnpinned = 'message.unpinned';
    case ChannelArchived = 'channel.archived';
    case MemberRoleChanged = 'member.role_changed';
    case ExtensionUpdated = 'extension.updated';
    case MessageHidden = 'message.hidden';
    case MessageRestored = 'message.restored';
}
