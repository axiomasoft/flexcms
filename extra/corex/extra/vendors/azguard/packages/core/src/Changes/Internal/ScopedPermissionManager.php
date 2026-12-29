<?php

declare(strict_types=1);

namespace AzGuard\Changes\Internal;

use AzGuard\Changes\ChangeResult;
use AzGuard\Changes\PermissionDetails;
use AzGuard\Context\Internal\RequiredTenant;
use AzGuard\Contracts\Changes\PermissionManager;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use AzGuard\Schema\Internal\SchemaBuilder;
use Packman\Attributes\Internal;

/**
 * The permissions of one panel and tenant: listed from the schema, changed through the change pipeline, which refuses
 * a dynamic permission on a panel without `dynamicPermissions()`.
 *
 * @internal made by the panel managers
 */
#[Internal]
final readonly class ScopedPermissionManager implements PermissionManager
{
    public function __construct(private ChangePipeline $pipeline, private SchemaBuilder $schema, private Panel $panel, private TenantRef $tenant) {}

    public function all(): array
    {
        return $this->schema->for($this->panel, $this->tenant())->permissions();
    }

    public function create(string $name, ?string $label = null, ?string $group = null, array $fields = [], ?string $description = null): ChangeResult
    {
        return $this->pipeline->createPermission($this->panel, $this->tenant(), $name, new PermissionDetails($label, $group, $description, $fields));
    }

    public function update(string $name, PermissionDetails $details): ChangeResult
    {
        return $this->pipeline->updatePermission($this->panel, $this->tenant(), $name, $details);
    }

    public function delete(string $name): ChangeResult
    {
        return $this->pipeline->deletePermission($this->panel, $this->tenant(), $name);
    }

    private function tenant(): TenantRef
    {
        return RequiredTenant::of($this->panel, $this->tenant);
    }
}
