<?php

declare(strict_types=1);

namespace Chatom\Members\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use LogicException;
use Packman\Attributes\Api;

/**
 * Raised when a membership command is rejected under lock.
 */
#[Api(since: '1.0')]
final class MembershipTransitionException extends ChatomException
{
    public static function fromOutcome(string $outcome, string $message): self
    {
        $code = ErrorCode::tryFrom($outcome)
            ?? throw new LogicException("Transition outcome [{$outcome}] is not an error identity.");

        return new self($code->value, $code->category(), $message);
    }
}
