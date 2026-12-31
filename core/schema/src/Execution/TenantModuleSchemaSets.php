<?php

declare(strict_types=1);

namespace Flex\Schema\Execution;

use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;
use Packman\Schema\Exceptions\SchemaSetException;

/**
 * Installs the module sets that packages declare as central in the tenant scope.
 *
 * A module migration records its tables in `mod_records`, which only the tenant scope creates, and the
 * central scope runs first. A central module set could therefore never run on an empty database.
 */
final readonly class TenantModuleSchemaSets implements SchemaSets
{
    /** @var array<string, SchemaSet> */
    private array $sets;

    public function __construct(SchemaSets $declared)
    {
        $sets = $owners = [];
        foreach ($declared->all() as $set) {
            $set = $set->scope === SchemaScope::Central && $set->lifecycle === SchemaLifecycle::Module ? self::inTenantScope($set) : $set;
            $sets[$set->id()] = $set;
            if ($set->scope !== SchemaScope::Tenant) {
                continue;
            }
            // Laravel tracks migrations by file name, so two sets of one scope must not share a name.
            $files = glob($set->path.'/*_*.php');
            foreach ($files !== false ? $files : [] as $file) {
                $name = basename($file);
                if (isset($owners[$name])) {
                    throw SchemaSetException::duplicateMigration(name: $name, first: $owners[$name], second: $set->id());
                }
                $owners[$name] = $set->id();
            }
        }
        $this->sets = $sets;
    }

    public function all(): array
    {
        return array_values($this->sets);
    }

    public function forScope(SchemaScope $scope, bool $includeModules): array
    {
        return array_values(array_filter($this->sets, static fn (SchemaSet $set): bool => $set->scope === $scope
            && ($includeModules || $set->lifecycle === SchemaLifecycle::Platform)));
    }

    public function get(string $id): SchemaSet
    {
        return $this->sets[$id] ?? throw SchemaSetException::unknownSet($id);
    }

    public function moduleSet(string $package): ?SchemaSet
    {
        return array_find($this->sets, static fn (SchemaSet $set): bool => $set->package === $package
            && $set->lifecycle === SchemaLifecycle::Module && $set->scope === SchemaScope::Tenant);
    }

    private static function inTenantScope(SchemaSet $set): SchemaSet
    {
        return new SchemaSet(
            package: $set->package,
            name: $set->name,
            scope: SchemaScope::Tenant,
            path: $set->path,
            version: $set->version,
            drivers: $set->drivers,
            lifecycle: $set->lifecycle,
            requires: $set->requires,
            prerequisiteSets: $set->prerequisiteSets,
        );
    }
}
