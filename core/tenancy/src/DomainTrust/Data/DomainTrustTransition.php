<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\DomainTrust\Data;

use DateTimeImmutable;
use FlexCMS\Tenancy\DomainTrust\Enums\DomainTrustChangeReason;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class DomainTrustTransition
{
    public function __construct(
        public string $accountId,
        public NormalizedHost $host,
        public int $oldGeneration,
        public int $newGeneration,
        public DomainTrustChangeReason $reason,
        public DateTimeImmutable $occurredAt,
    ) {}
}
