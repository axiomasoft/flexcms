<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Enums;

use Chatom\Errors\Enums\ChatomErrorCode;
use Chatom\Errors\Enums\ErrorCategory;
use Packman\Attributes\Api;
use Packman\Errors\Contracts\ErrorCode as PackmanErrorCode;
use Packman\Errors\Enums\ErrorCategory as PackmanErrorCategory;

#[Api(since: '1.0')]
enum WebhooksErrorCode: string implements PackmanErrorCode
{
    case UnknownEndpoint = 'webhooks.unknown_endpoint';

    public function value(): string
    {
        return $this->value;
    }

    public function category(): ErrorCategory
    {
        return match ($this) {
            self::UnknownEndpoint => ErrorCategory::NotFound,
        };
    }

    public function problemCategory(): PackmanErrorCategory
    {
        return ChatomErrorCode::mapCategory($this->category());
    }

    public function httpStatus(): int
    {
        return match ($this) {
            self::UnknownEndpoint => 404,
        };
    }

    public function title(): string
    {
        return match ($this) {
            self::UnknownEndpoint => 'Unknown webhook endpoint',
        };
    }
}
