<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Consumer;

/**
 * Immutable fenced worker lease backed by `<schema>.worker_leases`.
 */
final readonly class WorkerLease
{
    public function __construct(
        public string $leaseKey,
        public string $holderId,
        public int $fencingToken,
        public int $leaseVersion,
        public string $leaseToken,
        public string $expiresAtRaw,
    ) {}
}
