<?php

declare(strict_types=1);

namespace Flex\Access\Sources;

use AzGuard\Catalog\PermissionDefinition;
use AzGuard\Contracts\Sources\ProvidesPermissions;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use Closure;
use Flex\Foundation\Modules\Contracts\WithPermissions;
use Packman\Attributes\Internal;

/**
 * Feeds permissions declared by Flex module manifests (WithPermissions) directly into AzGuard.
 */
#[Internal]
final readonly class ModuleManifestPermissionSource implements ProvidesPermissions
{
    /**
     * @param  list<WithPermissions>|Closure(): list<WithPermissions>  $modules  A closure defers reading the module registry until the catalog is built.
     */
    public function __construct(
        private array|Closure $modules = [],
        private string $sourceId = 'flex-modules',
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

        foreach ($this->modules instanceof Closure ? ($this->modules)() : $this->modules as $module) {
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
