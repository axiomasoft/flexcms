<?php

declare(strict_types=1);

namespace Flex\Tenancy\Laravel\Support;

use Flex\Tenancy\Impersonation\Enums\ImpersonationProfile;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class ImpersonationPolicy
{
    public function __construct(
        public bool $enabled,
        public ImpersonationProfile $profile,
    ) {}
}
