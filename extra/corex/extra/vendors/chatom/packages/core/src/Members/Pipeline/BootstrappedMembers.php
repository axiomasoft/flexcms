<?php

declare(strict_types=1);

namespace Chatom\Members\Pipeline;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class BootstrappedMembers
{
    /** @param list<MembershipMutation> $members */
    public function __construct(public array $members) {}
}
