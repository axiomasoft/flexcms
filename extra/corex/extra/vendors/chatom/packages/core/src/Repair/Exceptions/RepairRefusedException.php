<?php

declare(strict_types=1);

namespace Chatom\Repair\Exceptions;

use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Packman\Attributes\Api;

/**
 * Apply refused before mutation (wrong space, verify-only, digest, identity).
 */
#[Api(since: '1.0')]
final class RepairRefusedException extends ChatomException
{
    /** @param array<string, scalar|null> $context */
    public static function forMessage(string $message, array $context = []): self
    {
        return new self(ErrorCode::RepairRefused->value, ErrorCode::RepairRefused->category(), $message, $context);
    }
}
