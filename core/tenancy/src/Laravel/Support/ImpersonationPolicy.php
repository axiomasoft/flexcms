<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Laravel\Support;

use FlexCMS\Tenancy\Impersonation\Enums\ImpersonationProfile;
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
