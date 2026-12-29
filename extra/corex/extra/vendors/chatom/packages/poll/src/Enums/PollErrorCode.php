<?php

declare(strict_types=1);

namespace Chatom\Poll\Enums;

use Chatom\Errors\Enums\ChatomErrorCode;
use Chatom\Errors\Enums\ErrorCategory;
use Packman\Attributes\Api;
use Packman\Errors\Contracts\ErrorCode as PackmanErrorCode;
use Packman\Errors\Enums\ErrorCategory as PackmanErrorCategory;

#[Api(since: '1.0')]
enum PollErrorCode: string implements PackmanErrorCode
{
    case InvalidVote = 'poll.invalid_vote';
    case InvalidState = 'poll.invalid_state';

    public function value(): string
    {
        return $this->value;
    }

    public function category(): ErrorCategory
    {
        return match ($this) {
            self::InvalidVote => ErrorCategory::Invalid,
            self::InvalidState => ErrorCategory::Conflict,
        };
    }

    public function problemCategory(): PackmanErrorCategory
    {
        return ChatomErrorCode::mapCategory($this->category());
    }

    public function httpStatus(): int
    {
        return match ($this) {
            self::InvalidVote => 422,
            self::InvalidState => 409,
        };
    }

    public function title(): string
    {
        return match ($this) {
            self::InvalidVote => 'Invalid poll vote',
            self::InvalidState => 'Invalid poll state',
        };
    }
}
