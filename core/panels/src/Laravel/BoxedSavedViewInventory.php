<?php

declare(strict_types=1);

namespace Flex\Panels\Laravel;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Foundation\Data\LifecyclePlanRef;
use Flex\Foundation\Foundation\Data\ModuleRef;
use Flex\Foundation\Foundation\Data\OwnerLease;
use Flex\Foundation\Foundation\Exceptions\LifecycleBlocked;
use Flex\Panels\Contracts\SavedViewInventory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Packman\Attributes\Internal;
use Packman\Panels\SavedViews\Data\SaveViewInput;
use Packman\Panels\SavedViews\Data\ViewContext;

/**
 * Default saved-view inventory for boxed/classic installations without external
 * shared view namespaces.
 */
#[Internal]
final readonly class BoxedSavedViewInventory implements SavedViewInventory
{
    private const string OWNER = 'axiomasoft/packman-panels';

    public function __construct(
        private ConnectionResolverInterface $connections,
    ) {}

    public function connection(DataScope $scope): ConnectionInterface
    {
        return $this->connections->connection();
    }

    public function scopes(DataScope $scope): array
    {
        return [];
    }

    public function targets(DataScope $scope, ViewContext $context, string $operation, ?string $id, ?SaveViewInput $input): array
    {
        return [];
    }

    public function hold(DataScope $scope, ModuleRef $module, LifecyclePlanRef $plan, ?OwnerLease $previous): OwnerLease
    {
        return new OwnerLease(
            owner: self::OWNER,
            namespace: $scope->accountId,
            revision: $plan->id,
            token: $previous->token ?? hash('sha256', $plan->id.':'.$module->package),
        );
    }

    public function verify(DataScope $scope, OwnerLease $lease): void
    {
        if ($lease->owner !== self::OWNER || $lease->namespace !== $scope->accountId || $lease->token === '') {
            throw new LifecycleBlocked('Invalid saved view owner lease.');
        }
    }

    public function release(DataScope $scope, OwnerLease $lease): void {}
}
