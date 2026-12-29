<?php

declare(strict_types=1);

namespace Chatom\Forum\Enums;

use Chatom\Errors\Enums\ChatomErrorCode;
use Chatom\Errors\Enums\ErrorCategory;
use Packman\Attributes\Api;
use Packman\Errors\Contracts\ErrorCode as PackmanErrorCode;
use Packman\Errors\Enums\ErrorCategory as PackmanErrorCategory;

#[Api(since: '1.0')]
enum ForumErrorCode: string implements PackmanErrorCode
{
    case SpaceMisconfigured = 'forum.space_misconfigured';

    public function value(): string
    {
        return $this->value;
    }

    public function category(): ErrorCategory
    {
        return match ($this) {
            self::SpaceMisconfigured => ErrorCategory::Internal,
        };
    }

    public function problemCategory(): PackmanErrorCategory
    {
        return ChatomErrorCode::mapCategory($this->category());
    }

    public function httpStatus(): int
    {
        return match ($this) {
            self::SpaceMisconfigured => 500,
        };
    }

    public function title(): string
    {
        return match ($this) {
            self::SpaceMisconfigured => 'Forum space misconfigured',
        };
    }
}
