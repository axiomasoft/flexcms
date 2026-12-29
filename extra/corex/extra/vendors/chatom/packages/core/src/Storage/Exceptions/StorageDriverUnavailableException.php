<?php

declare(strict_types=1);

namespace Chatom\Storage\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;

/**
 * Raised when an stored binary cannot be stored because no real storage
 * driver is configured (the Null driver is active). Storage is an
 * infra-dependent feature: silently faking a locator would persist a reference
 * to bytes that were never written, so the core fails fast instead.
 */
#[Api(since: '1.0')]
final class StorageDriverUnavailableException extends ChatomException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::StorageDriverUnavailable->value, ErrorCode::StorageDriverUnavailable->category(), $message, $context);
    }
}
