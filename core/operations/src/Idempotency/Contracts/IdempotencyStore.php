<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Idempotency\Contracts;

use FlexCMS\Operations\Idempotency\Data\IdempotencyAttempt;
use FlexCMS\Operations\Idempotency\Data\IdempotencyScope;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Durable tenant-local admission and semantic-outcome store for mutations. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface IdempotencyStore
{
    public function begin(
        IdempotencyScope $scope,
        string $key,
        string $requestFingerprint,
        string $contractHash,
    ): IdempotencyAttempt;

    /** Claim an expired lease only after the caller has established rollback/reconciliation safety. */
    public function takeover(IdempotencyAttempt $attempt): IdempotencyAttempt;

    public function complete(IdempotencyAttempt $attempt, string $outcomeJson): void;

    public function fail(IdempotencyAttempt $attempt, string $outcomeJson): void;

    /** Delete expired terminal rows from the active tenant database. */
    public function prune(): int;
}
