<?php

declare(strict_types=1);

namespace Chatom\Members\Pipeline;

use Chatom\Members\Enums\MemberRole;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class MembershipMutation
{
    public function __construct(public string $channelId, public string $memberId, public ?MemberRole $role = null, public string $memberType = 'user', public ?string $eventId = null) {}
}
