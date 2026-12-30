<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Data;

/**
 * Immutable lease token issued for non-transactional module lifecycle operations via sys_lifecycle_locks.
 */
final readonly class LockToken
{
    public function __construct(
        public string $lockKey,
        public string $ownerToken,
        public string $operation,
        public string $acquiredAt,
        public string $leaseUntil,
    ) {}
}
