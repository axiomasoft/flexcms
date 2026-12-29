<?php

declare(strict_types=1);

namespace Chatom\Realtime\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Names the realtime channels a broadcast driver publishes on. Hosts authorize the same names in routes/channels.php,
 * and may rebind the namer, for example to cooperate with a tenancy library that prefixes channels itself.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ChannelNamer
{
    /** The private channel a chat channel's events fan out on. */
    public function channel(SpaceId $space, string $channelId): string;

    /** The presence channel a chat channel's typing and presence events fan out on. */
    public function presence(SpaceId $space, string $channelId): string;

    /** The private channel of one actor's viewer-scoped events. */
    public function user(ActorRef $actor): string;
}
