<?php

declare(strict_types=1);

namespace Chatom\ReadState\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationCommand;
use Packman\Attributes\Internal;

#[Internal]
final readonly class MarkReadInput implements OperationCommand
{
    public function __construct(public string $channelId, public string $space, public Actor $reader, public ?string $upToMessageId = null) {}

    public function targetSpace(): string
    {
        return $this->space;
    }

    public function identity(): array
    {
        return ['actor' => $this->reader, 'channel' => $this->channelId];
    }
}
