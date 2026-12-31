<?php

declare(strict_types=1);

namespace Flex\Foundation\Foundation\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Foundation\Data\LifecyclePlan;
use Flex\Foundation\Foundation\Data\LifecyclePlanRef;
use Flex\Foundation\Foundation\Data\LifecycleStatus;
use Flex\Foundation\Foundation\Data\ModuleId;
use Flex\Foundation\Foundation\Data\PlanDigest;
use Flex\Foundation\Foundation\Enums\LifecycleAction;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface LifecyclePlans
{
    public function plan(DataScope $scope, ModuleId $module, LifecycleAction $action): LifecyclePlan;

    public function inspect(DataScope $scope, LifecyclePlanRef $ref): LifecycleStatus;

    public function apply(DataScope $scope, LifecyclePlanRef $ref, PlanDigest $digest): LifecycleStatus;
}
