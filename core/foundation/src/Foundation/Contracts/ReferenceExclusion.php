<?php

declare(strict_types=1);

namespace Flex\Foundation\Foundation\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Foundation\Data\LifecyclePlanRef;
use Flex\Foundation\Foundation\Data\ModuleRef;
use Flex\Foundation\Foundation\Data\OwnerLease;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface ReferenceExclusion
{
    public function hold(DataScope $scope, ModuleRef $module, LifecyclePlanRef $plan, ?OwnerLease $previous): OwnerLease;

    /** Assert the durable writer exclusion still covers the full transition commit. */
    public function verify(DataScope $scope, OwnerLease $lease): void;

    public function release(DataScope $scope, OwnerLease $lease): void;
}
