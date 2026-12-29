<?php

declare(strict_types=1);

namespace Chatom\Channels\Contracts;

use BackedEnum;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * An action a channel type can grant to a member role. Implemented by string-backed enums: core's ChannelAction and
 * the action enum a plugin registers with PluginRegistrar::channelActions(). The backing value is the grant key used
 * in ChannelTypeDefinition::$grants and in `chatom.channel_types.<type>.grants`.
 *
 * @property-read string $value
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface GrantableAction extends BackedEnum {}
