<?php

declare(strict_types=1);

namespace Flex\Foundation\Foundation\Internal;

use Closure;
use Flex\Foundation\Context\Contracts\WorkScopeRunner;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Foundation\Contracts\LifecycleInventory;
use Flex\Foundation\Foundation\Data\ModuleRef;
use Packman\Attributes\Internal;

/**
 * Default single-scope lifecycle inventory for boxed/classic installations.
 * Executes owner probes inside the verified WorkScopeRunner frame.
 */
#[Internal]
final readonly class BoxedLifecycleInventory implements LifecycleInventory
{
    public function __construct(
        private WorkScopeRunner $workScopeRunner,
    ) {}

    /** @return list<DataScope> */
    public function scopes(DataScope $operator, ModuleRef $target): array
    {
        return [$operator];
    }

    /** @return list<string> */
    public function owners(DataScope $scope, ModuleRef $target): array
    {
        return [];
    }

    public function revision(DataScope $operator, ModuleRef $target): string
    {
        return hash('sha256', json_encode([
            $operator->deploymentId,
            $operator->accountId,
            $operator->accountIncarnation,
            $operator->bindingId,
            $operator->bindingGeneration,
            $operator->restoreEpoch,
            $target->package,
        ], JSON_THROW_ON_ERROR));
    }

    public function run(DataScope $scope, Closure $operation): mixed
    {
        return $this->workScopeRunner->run($scope, $operation);
    }
}
