<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Contracts;

/**
 * Declares permissions contributed to AzGuard via ModuleManifestPermissionSource.
 * Must return only scalars and arrays (no Closures).
 */
interface WithPermissions
{
    /**
     * @return list<string|array{key: string, group?: string, description?: string, scopeable?: bool}>
     */
    public function permissions(): array;
}
