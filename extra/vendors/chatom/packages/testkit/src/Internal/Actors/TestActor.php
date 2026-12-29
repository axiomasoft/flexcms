<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Actors;

use Chatom\Actors\Contracts\Actor;
use Packman\Attributes\Internal;

#[Internal]
final readonly class TestActor implements Actor
{
    public function __construct(private string $id) {}

    public function getChatomId(): string
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return $this->id;
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}
