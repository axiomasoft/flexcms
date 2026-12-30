<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Access;

/**
 * Pluggable module/vertical permission contributor replacing the monolithic
 * `SystemRoleCatalogDefinition` (SDK contract). Collisions are rejected at manifest compile time.
 * Implementations return constant declarative data and perform zero I/O.
 */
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
