<?php

declare(strict_types=1);

namespace Flex\Tenancy\Impersonation\Data;

use DateTimeImmutable;
use Flex\Tenancy\Impersonation\Enums\ImpersonationProfile;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ImpersonationAuditEvent
{
    public function __construct(
        public string $event,
        public string $accountId,
        public string $grantId,
        public string $staffIdentityId,
        public string $targetUserId,
        public string $reason,
        public ImpersonationProfile $profile,
        public DateTimeImmutable $occurredAt,
        public ?DateTimeImmutable $expiresAt = null,
    ) {}
}
