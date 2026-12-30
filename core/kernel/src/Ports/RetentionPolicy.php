<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Ports;

use DateTimeImmutable;

/**
 * Pure statutory and lifecycle retention policy contract.
 */
interface RetentionPolicy
{
    public function policyCode(): string;

    public function retentionDays(): int;

    public function isDeletionBlocked(DateTimeImmutable $now): bool;

    public function retainUntil(): ?DateTimeImmutable;
}
