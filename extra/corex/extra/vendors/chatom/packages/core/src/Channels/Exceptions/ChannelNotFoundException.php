<?php

declare(strict_types=1);

namespace Chatom\Channels\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class ChannelNotFoundException extends ChatomException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::ChannelNotFound->value, ErrorCode::ChannelNotFound->category(), $message, $context);
    }
}
