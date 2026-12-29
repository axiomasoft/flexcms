<?php

declare(strict_types=1);

namespace Chatom\Errors\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Packman\Attributes\Api;

/** A command/query DTO rejected its own arguments (constructor invariant). */
#[Api(since: '1.0')]
final class InvalidCommandException extends ChatomException
{
    public static function field(string $command, string $field, string $rule): self
    {
        return new self(
            ErrorCode::InvalidCommand->value,
            ErrorCode::InvalidCommand->category(),
            "{$command}::\${$field} {$rule}.",
            ['command' => $command, 'field' => $field],
        );
    }
}
