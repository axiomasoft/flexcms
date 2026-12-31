<?php

declare(strict_types=1);

namespace Flex\Search\Rebuild\Contracts;

use Flex\Foundation\Context\Data\OperationKey;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Search\Rebuild\Data\GenerationRef;
use Flex\Search\Rebuild\Data\RebuildInput;
use Flex\Search\Rebuild\Data\RebuildPlan;
use Flex\Search\Rebuild\Data\RebuildPlanRef;
use Flex\Search\Rebuild\Data\RebuildRef;
use Flex\Search\Rebuild\Data\RebuildStatus;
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
