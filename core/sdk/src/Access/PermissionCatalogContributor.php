<?php

declare(strict_types=1);

namespace Flex\Sdk\Access;

/** Module declarations collected before the permission catalogue is compiled. */
interface PermissionCatalogContributor
{
    /**
     * @return list<PermissionDefinition>
     */
    public function permissions(): array;

    /**
     * @return list<RolePresetGrant>
     */
    public function rolePresetGrants(): array;
}
