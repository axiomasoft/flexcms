<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationCommand;
use Packman\Attributes\Internal;

#[Internal]
final readonly class PinInput implements OperationCommand
{
    public function __construct(public string $messageId, public string $channelId, public string $space, public Actor $actor) {}

    public function targetSpace(): string
    {
        return $this->space;
    }

    public function identity(): array
    {
        return ['actor' => $this->actor, 'channel' => $this->channelId, 'message' => $this->messageId];
    }
}
