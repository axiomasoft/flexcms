<?php

declare(strict_types=1);

namespace Chatom\Members\Enums;

use Packman\Attributes\Api;

/**
 * Role of a member within a channel. Concrete grants per role come from the
 * ChannelTypeDefinition; this enum only names the role.
 */
#[Api(since: '1.0')]
enum MemberRole: string
{
    case Owner = 'owner';
    case Moderator = 'moderator';
    case Member = 'member';
    case Guest = 'guest';

    /**
     * Whether the role carries elevated (management) privileges.
     */
    public function isPrivileged(): bool
    {
        return match ($this) {
            self::Owner, self::Moderator => true,
            self::Member, self::Guest => false,
        };
    }
}
