<?php

declare(strict_types=1);

namespace Chatom\Pins\Events;

use Chatom\Pins\Data\PinView;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class MessagePinned
{
    public function __construct(
        public SpaceId $space,
        public PinView $pin,
    ) {}
}
