<?php

declare(strict_types=1);

namespace Chatom\Channels\Events;

use Chatom\Channels\Data\ChannelView;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ChannelArchived
{
    public function __construct(
        public SpaceId $space,
        public ChannelView $channel,
        public bool $archived = true,
    ) {}
}
