<?php

declare(strict_types=1);

namespace Flex\Foundation\Context\Contracts;

use Closure;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Data\Data\DataScope;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface WorkScopeRunner
{
    /**
     * @template T
     *
     * @param  Closure(TenantContext): T  $work
     * @return T
     */
    public function run(DataScope $scope, Closure $work): mixed;
}
