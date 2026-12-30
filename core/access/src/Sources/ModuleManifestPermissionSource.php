<?php

declare(strict_types=1);

namespace FlexCMS\Access\Sources;

use AzGuard\Catalog\PermissionDefinition;
use AzGuard\Contracts\Sources\ProvidesPermissions;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use FlexCMS\Foundation\Modules\Contracts\WithPermissions;

/**
 * Feeds permissions declared by CoreX module manifests (WithPermissions) directly into AzGuard.
 */
final readonly class ModuleManifestPermissionSource implements ProvidesPermissions
{
    /**
     * @param  list<WithPermissions>  $modules
     */
    public function __construct(
        private array $modules = [],
        private string $sourceId = 'corex-modules',
    ) {}

    public function id(): string
    {
        return $this->sourceId;
    }

    public function isDynamic(): bool
    {
        return false;
    }

    /**
     * @return iterable<PermissionDefinition>
     */
    public function permissions(Panel $panel, ?TenantRef $tenant = null): iterable
    {
        $seen = [];

        foreach ($this->modules as $module) {
            foreach ($module->permissions() as $entry) {
                if (is_string($entry)) {
                    $key = $entry;
                    $group = null;
                    $description = null;
                } else {
                    $key = $entry['key'];
                    $group = $entry['group'] ?? null;
                    $description = $entry['description'] ?? null;
                }

                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;

                yield new PermissionDefinition(
                    local: $key,
                    authority: PermissionAuthority::Grants,
                    label: $key,
                    group: $group,
                    description: $description,
                );
            }
        }
    }
}
