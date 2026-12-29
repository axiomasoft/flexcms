<?php

declare(strict_types=1);

namespace Chatom\Channels\Enums;

use Chatom\Channels\Contracts\GrantableAction;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * The actions core grants within a channel. The matrix of which MemberRole may perform which action is declared per
 * channel type in a ChannelTypeDefinition. Plugins add their own actions as a separate GrantableAction enum.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum ChannelAction: string implements GrantableAction
{
    case SendMessage = 'send_message';
    case EditOwnMessage = 'edit_own_message';
    case DeleteOwnMessage = 'delete_own_message';
    case DeleteAnyMessage = 'delete_any_message';
    case AddMembers = 'add_members';
    case RemoveMembers = 'remove_members';
    case UpdateChannel = 'update_channel';
    case PinMessage = 'pin_message';
    case MuteMembers = 'mute_members';
    case AddReaction = 'add_reaction';
    case InteractWithExtension = 'interact_with_extension';
}
