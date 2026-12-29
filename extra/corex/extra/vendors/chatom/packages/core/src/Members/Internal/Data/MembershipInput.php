<?php

declare(strict_types=1);

namespace Chatom\Members\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Members\Enums\MemberRole;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationCommand;
use DateTimeInterface;
use Packman\Attributes\Internal;

#[Internal]
final readonly class MembershipInput implements OperationCommand
{
    public function __construct(public string $channelId, public string $space, public Actor $member, public Actor $caller, public ?MemberRole $role = null, public ?DateTimeInterface $until = null, public ?int $expectedRevision = null) {}

    public function targetSpace(): string
    {
        return $this->space;
    }

    public function identity(): array
    {
        return ['actor' => $this->caller, 'channel' => $this->channelId, 'member' => $this->member];
    }
}
