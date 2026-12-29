<?php

declare(strict_types=1);

namespace Chatom\Channels\Data;

use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class FindChannel
{
    public function __construct(public ChannelId $channel, public ?SpaceId $space = null) {}
}
