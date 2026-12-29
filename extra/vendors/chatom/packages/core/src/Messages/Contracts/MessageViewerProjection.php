<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Data\ViewerMessageState;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface MessageViewerProjection
{
    /** @param list<MessageSnapshot> $messages
     * @return array<string, ViewerMessageState>
     */
    public function forPage(SpaceId $space, ActorRef $viewer, array $messages, ?ChannelId $singleChannel = null): array;
}
