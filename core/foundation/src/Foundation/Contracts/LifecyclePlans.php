<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Foundation\Contracts;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Foundation\Data\LifecyclePlan;
use FlexCMS\Foundation\Foundation\Data\LifecyclePlanRef;
use FlexCMS\Foundation\Foundation\Data\LifecycleStatus;
use FlexCMS\Foundation\Foundation\Data\ModuleId;
use FlexCMS\Foundation\Foundation\Data\PlanDigest;
use FlexCMS\Foundation\Foundation\Enums\LifecycleAction;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface LifecyclePlans
{
    public function plan(DataScope $scope, ModuleId $module, LifecycleAction $action): LifecyclePlan;

    public function inspect(DataScope $scope, LifecyclePlanRef $ref): LifecycleStatus;

    public function apply(DataScope $scope, LifecyclePlanRef $ref, PlanDigest $digest): LifecycleStatus;
}
