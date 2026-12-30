<?php

declare(strict_types=1);

namespace FlexCMS\Search\Rebuild\Contracts;

use FlexCMS\Foundation\Context\Data\OperationKey;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Search\Rebuild\Data\GenerationRef;
use FlexCMS\Search\Rebuild\Data\RebuildInput;
use FlexCMS\Search\Rebuild\Data\RebuildPlan;
use FlexCMS\Search\Rebuild\Data\RebuildPlanRef;
use FlexCMS\Search\Rebuild\Data\RebuildRef;
use FlexCMS\Search\Rebuild\Data\RebuildStatus;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
interface SearchRebuilds
{
    public function plan(DataScope $scope, RebuildInput $input): RebuildPlan;

    public function start(DataScope $scope, RebuildPlanRef $plan, OperationKey $key): RebuildRef;

    public function inspect(DataScope $scope, RebuildRef $ref): RebuildStatus;

    public function cancel(DataScope $scope, RebuildRef $ref): RebuildStatus;

    public function rollback(DataScope $scope, RebuildRef $ref, GenerationRef $expected): RebuildRef;
}
