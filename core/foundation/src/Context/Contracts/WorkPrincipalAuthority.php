<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Context\Contracts;

use Closure;
use FlexCMS\Foundation\Context\Data\ScopePrincipal;
use FlexCMS\Foundation\Context\Data\TenantContext;
use FlexCMS\Foundation\Data\Data\DataScope;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface WorkPrincipalAuthority
{
    public function current(TenantContext $context): ScopePrincipal;

    /**
     * Revalidate live membership and service grants, install the principal and restore the outer frame.
     *
     * @template T
     *
     * @param Closure():T $work
     * @return T */
    public function run(DataScope $scope, TenantContext $context, bool $durable, Closure $work): mixed;
}
