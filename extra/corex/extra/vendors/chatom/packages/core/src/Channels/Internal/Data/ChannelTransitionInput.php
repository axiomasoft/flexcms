<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationCommand;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ChannelTransitionInput implements OperationCommand
{
    /** @param array<string, mixed> $attributes */
    public function __construct(public string $channelId, public string $space, public Actor $actor, public int $expectedRevision, public array $attributes = []) {}

    public function targetSpace(): string
    {
        return $this->space;
    }

    public function identity(): array
    {
        return ['actor' => $this->actor, 'channel' => $this->channelId];
    }
}
