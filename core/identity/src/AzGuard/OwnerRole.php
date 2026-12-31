<?php

declare(strict_types=1);

namespace Flex\Identity\AzGuard;

use AzGuard\Contracts\Scopes\AssignmentScopeDefinition;
use AzGuard\Roles\Attributes\Role;
use AzGuard\Roles\Attributes\SuperAdmin;
use AzGuard\Roles\BaseRole;
use Illuminate\Contracts\Foundation\Application;

#[Role(self::KEY, label: 'Owner')]
#[SuperAdmin]
final class OwnerRole extends BaseRole
{
    public const string KEY = 'owner';

    public function __construct(
        private readonly Application $app,
    ) {}

    /** @return list<string> */
    public function permissions(): array
    {
        return [];
    }

    /** @return list<AssignmentScopeDefinition> */
    public function scopes(): array
    {
        $scopes = [];
        foreach ($this->app->tagged(AssignmentScopeDefinition::class) as $scope) {
            if ($scope instanceof AssignmentScopeDefinition) {
                $scopes[] = $scope;
            }
        }

        return $scopes;
    }
}
