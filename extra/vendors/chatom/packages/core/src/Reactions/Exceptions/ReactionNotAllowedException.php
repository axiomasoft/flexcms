<?php

declare(strict_types=1);

namespace Chatom\Reactions\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;

/**
 * Raised when an actor may not react to a message: they are not an active member,
 * the channel type disables reactions, or their role lacks the AddReaction grant
 * (the rule lives in SenderAuthorization::canReact — both flag AND grant).
 */
#[Api(since: '1.0')]
final class ReactionNotAllowedException extends ChatomException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::ReactionNotAllowed->value, ErrorCode::ReactionNotAllowed->category(), $message, $context);
    }
}
