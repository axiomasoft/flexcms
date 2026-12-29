<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationCommand;
use Packman\Attributes\Internal;

#[Internal]
final readonly class OpenDirectInput implements OperationCommand
{
    public function __construct(public Actor $first, public Actor $second, public string $space) {}

    public function targetSpace(): string
    {
        return $this->space;
    }

    public function identity(): array
    {
        return ['actor' => $this->first, 'member' => $this->second];
    }
}
