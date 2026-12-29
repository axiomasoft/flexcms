<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class FindMessage
{
    public function __construct(public MessageId $message, public ?SpaceId $space = null, public bool $includeContributions = true) {}
}
