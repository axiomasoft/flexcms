<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\DomainTrust\Events;

use FlexCMS\Tenancy\DomainTrust\Data\DomainTrustTransition;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class DomainTrustChanged
{
    public function __construct(public readonly DomainTrustTransition $transition) {}
}
