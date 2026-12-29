<?php

declare(strict_types=1);

namespace Chatom\Documents\Data;

use Chatom\Messages\Data\MessageId;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class NodeStateReference
{
    public function __construct(public MessageId $message, public string $nodeSlug, public string $instanceId)
    {
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*\.[a-z0-9]+(?:-[a-z0-9]+)*$/D', $nodeSlug) !== 1
            || preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $instanceId) !== 1) {
            throw new InvalidArgumentException('Invalid registered node slug or instance ID.');
        }
    }
}
