<?php

declare(strict_types=1);

namespace Chatom\Members\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;

/**
 * The actor holds no active seat in the channel, or may not view it (`403 not_a_member`). A member whose action is
 * denied gets `ActionNotAllowedException`; a rejected role, mute or removal transition gets
 * `MembershipTransitionException`.
 */
#[Api(since: '1.0')]
final class NotAMemberException extends ChatomException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::NotAMember->value, ErrorCode::NotAMember->category(), $message, $context);
    }
}
