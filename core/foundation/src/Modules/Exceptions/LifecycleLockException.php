<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Thrown when a PostgreSQL transaction advisory lock or sys_lifecycle_locks lease cannot be acquired or verified.
 */
final class LifecycleLockException extends RuntimeException
{
    public const string XACT_LOCK_UNAVAILABLE = 'xact_lock_unavailable';

    public const string LEASE_HELD_BY_OTHER = 'lease_held_by_other';

    public const string LEASE_NOT_OWNED = 'lease_not_owned';

    public const string UNSUPPORTED_DRIVER = 'unsupported_driver';

    /** @param array<string, mixed> $context */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $context = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct("[{$errorCode}] {$message}", 0, $previous);
    }
}
