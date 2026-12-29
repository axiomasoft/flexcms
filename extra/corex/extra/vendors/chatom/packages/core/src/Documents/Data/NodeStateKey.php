<?php

declare(strict_types=1);

namespace Chatom\Documents\Data;

use Chatom\Messages\Data\MessageId;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class NodeStateKey
{
    public function __construct(public SpaceId $space, public MessageId $message, public string $nodeSlug, public string $instanceId)
    {
        new NodeStateReference($message, $nodeSlug, $instanceId);
    }
}
