<?php

declare(strict_types=1);

namespace Chatom\Channels\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;

/** A write that an archived (read-only) channel refuses until it is unarchived. */
#[Api(since: '1.0')]
final class ChannelArchivedException extends ChatomException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::ChannelArchived->value, ErrorCode::ChannelArchived->category(), $message, $context);
    }
}
