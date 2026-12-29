<?php

declare(strict_types=1);

namespace Chatom\Poll\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Poll\Enums\PollErrorCode;
use Packman\Attributes\Api;
use Packman\Errors\Data\ErrorDescriptor;

/** Domain error raised on invalid poll vote or inconsistent poll state. */
#[Api(since: '1.0')]
final class InvalidPollException extends ChatomException
{
    public static function invalidVote(string $message, ?string $optionId = null): self
    {
        $context = $optionId === null ? [] : ['option_id' => $optionId];

        return new self(
            PollErrorCode::InvalidVote->value,
            PollErrorCode::InvalidVote->category(),
            $message,
            $context,
        );
    }

    public static function invalidState(string $message, ?string $instanceId = null): self
    {
        $context = $instanceId === null ? [] : ['instance_id' => $instanceId];

        return new self(
            PollErrorCode::InvalidState->value,
            PollErrorCode::InvalidState->category(),
            $message,
            $context,
        );
    }

    public function errorDescriptor(): ErrorDescriptor
    {
        $code = PollErrorCode::from($this->errorCode());

        return new ErrorDescriptor(
            code: $code,
            category: $code->problemCategory(),
            retryable: false,
            details: $this->context(),
        );
    }
}
