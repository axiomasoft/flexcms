<?php

declare(strict_types=1);

namespace Chatom\Members\Internal\Data;

use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Internal\Enums\MembershipTransitionCode;
use Chatom\Members\Models\ChannelMember;
use Packman\Attributes\Internal;

/**
 * Typed outcome of one membership command after locks are held.
 */
#[Internal]
final readonly class MembershipTransitionResult
{
    public function __construct(
        public MembershipTransitionCode $code,
        public ?ChannelMember $member = null,
        public ?MemberRole $previousRole = null,
    ) {}

    public static function unchanged(?ChannelMember $member = null): self
    {
        return new self(code: MembershipTransitionCode::Unchanged, member: $member);
    }

    public static function created(ChannelMember $member, ?MemberRole $previousRole = null): self
    {
        return new self(
            code: MembershipTransitionCode::Created,
            member: $member,
            previousRole: $previousRole,
        );
    }

    public static function rejected(MembershipTransitionCode $code): self
    {
        return new self(code: $code);
    }
}
