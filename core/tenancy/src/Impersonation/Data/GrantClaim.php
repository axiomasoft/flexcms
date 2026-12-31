<?php

declare(strict_types=1);

namespace Flex\Tenancy\Impersonation\Data;

use DateTimeImmutable;
use Flex\Tenancy\Impersonation\Enums\ImpersonationProfile;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class GrantClaim
{
    public function __construct(
        public string $grantId,
        public string $staffIdentityId,
        public string $accountId,
        public ImpersonationProfile $profile,
        public DateTimeImmutable $now,
    ) {}
}
