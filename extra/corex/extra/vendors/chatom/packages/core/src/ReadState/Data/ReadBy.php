<?php

declare(strict_types=1);

namespace Chatom\ReadState\Data;

use Chatom\Messages\Data\MessageId;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ReadBy
{
    public function __construct(public MessageId $message, public ?SpaceId $space = null) {}
}
