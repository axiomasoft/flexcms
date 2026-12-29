<?php

declare(strict_types=1);

namespace Chatom\Attachments\Enums;

use Chatom\Errors\Enums\ChatomErrorCode;
use Chatom\Errors\Enums\ErrorCategory;
use Packman\Attributes\Api;
use Packman\Errors\Contracts\ErrorCode as PackmanErrorCode;
use Packman\Errors\Enums\ErrorCategory as PackmanErrorCategory;

#[Api(since: '1.0')]
enum AttachmentsErrorCode: string implements PackmanErrorCode
{
    case TooLarge = 'attachments.too_large';
    case Disabled = 'attachments.disabled';

    public function value(): string
    {
        return $this->value;
    }

    public function category(): ErrorCategory
    {
        return match ($this) {
            self::TooLarge => ErrorCategory::TooLarge,
            self::Disabled => ErrorCategory::Invalid,
        };
    }

    public function problemCategory(): PackmanErrorCategory
    {
        return ChatomErrorCode::mapCategory($this->category());
    }

    public function httpStatus(): int
    {
        return match ($this) {
            self::TooLarge => 413,
            self::Disabled => 422,
        };
    }

    public function title(): string
    {
        return match ($this) {
            self::TooLarge => 'Attachment too large',
            self::Disabled => 'Attachments disabled',
        };
    }
}
