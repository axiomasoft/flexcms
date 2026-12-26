<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Contracts;

/**
 * Allows optional modules (e.g. Storefront, Forms, Extensions) to contribute
 * permission actions to the Sites permission group without core hardcoding them.
 */
interface ModulePermissionContributor
{
    /** @return list<string> */
    public function modulePermissions(): array;
}
