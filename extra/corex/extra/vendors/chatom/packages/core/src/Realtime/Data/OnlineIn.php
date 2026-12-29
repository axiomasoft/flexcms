<?php

declare(strict_types=1);

namespace Chatom\Realtime\Data;

use Chatom\Channels\Data\ChannelId;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class OnlineIn
{
    public function __construct(public ChannelId $channel, public ?SpaceId $space = null) {}
}
