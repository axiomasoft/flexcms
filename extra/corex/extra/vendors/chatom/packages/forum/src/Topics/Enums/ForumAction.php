<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Enums;

use Chatom\Channels\Contracts\GrantableAction;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * The actions the forum grants in a forum_topic channel, next to core's ChannelAction. Registered with
 * PluginRegistrar::channelActions(), so the values are valid in `chatom.channel_types.<type>.grants`.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum ForumAction: string implements GrantableAction
{
    /** Open a topic; checked against the role a new author is seated with (chatom-forum.creator_role). */
    case CreateTopic = 'create_topic';

    /** Mark a post as the topic's answer. */
    case AcceptAnswer = 'accept_answer';

    /** Apply a restricted tag. */
    case ManageTags = 'manage_tags';
}
