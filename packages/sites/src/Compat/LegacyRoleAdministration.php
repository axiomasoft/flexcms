<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Compat;

use CoreX\Context\Contracts\Principal;

/**
 * Temporary compatibility alias for CoreX\Access\Roles\RoleAdministration.
 * Removed in P04 when packages/sites migrates to AzGuard role administration.
 *
 * @deprecated Temporary P03 compatibility shim; removed in P04.
 */
interface LegacyRoleAdministration
{
    public function create(string $slug, string $label): string;

    public function setScope(string $roleId, string $entityKey, string $action, LegacyScope $scope): void;

    public function assign(string $roleId, Principal $principal): void;

    public function unassign(string $roleId, Principal $principal): void;
}
