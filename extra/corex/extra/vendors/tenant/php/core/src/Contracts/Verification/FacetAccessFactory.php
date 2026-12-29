<?php

declare(strict_types=1);

namespace Tenant\Contracts\Verification;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Tenant\Contracts\Context\FacetAccess;

/**
 * Converts a trusted host route descriptor into an owner-specific FacetAccess token.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface FacetAccessFactory
{
    /**
     * @param  array<string, mixed>  $route
     * @param  array<string, mixed>  $options
     */
    public function fromRoute(array $route, array $options = []): FacetAccess;
}
