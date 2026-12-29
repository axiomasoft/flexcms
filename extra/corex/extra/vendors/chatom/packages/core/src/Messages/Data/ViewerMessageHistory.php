<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Enums\MessageHistoryOrder;
use Chatom\Spaces\Data\SpaceId;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ViewerMessageHistory
{
    public function __construct(
        public SpaceId $space, public ChannelId $channel, public ActorRef $viewer,
        public MessageHistoryOrder $order = MessageHistoryOrder::CreatedAtDescending,
        public ?string $cursor = null, public int $limit = 50,
    ) {
        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('History limit must be in 1..100.');
        }
    }
}
