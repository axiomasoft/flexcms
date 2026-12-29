<?php

declare(strict_types=1);

use CoreX\Access\Enums\Scope;
use CoreX\Access\Roles\RoleAdministration;
use FlexCMS\Sites\Compat\LegacyRoleAdministration;
use FlexCMS\Sites\Compat\LegacyScope;

/*
 * Temporary P03 compatibility aliases for removed CoreX\Access symbols still
 * referenced by packages/sites and packages/publication until P04.
 */
if (! enum_exists('CoreX\\Access\\Enums\\Scope', false)) {
    class_alias(LegacyScope::class, Scope::class);
}

if (! interface_exists('CoreX\\Access\\Roles\\RoleAdministration', false)) {
    class_alias(LegacyRoleAdministration::class, RoleAdministration::class);
}
