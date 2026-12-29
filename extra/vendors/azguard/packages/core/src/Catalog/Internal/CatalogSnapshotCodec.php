<?php

declare(strict_types=1);

namespace AzGuard\Catalog\Internal;

use AzGuard\Catalog\PermissionDefinition;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Policies\PolicyBinding;
use BackedEnum;
use Packman\Attributes\Internal;
use Throwable;
use UnitEnum;

/**
 * @internal Serializes a compiled PanelCatalog into scalar snapshot arrays and restores cached snapshots safely.
 *
 * @phpstan-import-type Snapshot from PanelCatalog
 */
#[Internal]
final class CatalogSnapshotCodec
{
    /**
     * Scalars only: no object, closure or service, so the snapshot can be written as a PHP array.
     *
     * @return Snapshot
     */
    public static function encode(PanelCatalog $catalog): array
    {
        $owners = $catalog->owners();
        $permissions = [];

        foreach ($catalog->staticDefinitions() as $local => $definition) {
            $permissions[] = [
                'local' => $local,
                'authority' => $definition->authority->value,
                'label' => $definition->label,
                'group' => $definition->group,
                'description' => $definition->description,
                'case' => $definition->case === null ? null : ['enum' => $definition->case::class, 'name' => $definition->case->name],
                'resource_model' => $definition->resourceModel,
                'source' => $owners[$local]['source'],
                'origin' => $owners[$local]['origin'],
            ];
        }

        $bindings = [];
        foreach ($catalog->policyBindings() as $local => $binding) {
            $bindings[$local] = [
                'permission' => $binding->permission instanceof BackedEnum ? ['enum' => $binding->permission::class, 'name' => $binding->permission->name] : $binding->permission,
                'kind' => $binding->kind,
                'policy' => $binding->policy,
                'method' => $binding->method,
                'ability' => $binding->ability,
                'resource_model' => $binding->resourceModel,
            ];
        }

        return [
            'panel' => $catalog->panel(),
            'prefix' => $catalog->prefix(),
            'dynamic' => $catalog->isDynamic(),
            'sources' => $catalog->sources(),
            'permissions' => $permissions,
            'bindings' => $catalog->bindings(),
            'binding_methods' => $catalog->bindingMethods(),
            'policy_bindings' => $bindings,
            'ability_index' => $catalog->abilityIndex(),
            'roles' => $catalog->roles(),
        ];
    }

    /**
     * Restores a catalog from its cached snapshot; returns null when the snapshot does not describe a valid catalog.
     *
     * @param  array<mixed>  $snapshot
     */
    public static function decode(array $snapshot): ?PanelCatalog
    {
        try {
            /** @var Snapshot $snapshot */
            $permissions = [];
            foreach ($snapshot['permissions'] as $entry) {
                $case = $entry['case'] === null ? null : constant($entry['case']['enum'].'::'.$entry['case']['name']);

                $permissions[] = [
                    'definition' => new PermissionDefinition(
                        local: $entry['local'],
                        authority: PermissionAuthority::from($entry['authority']),
                        label: $entry['label'],
                        group: $entry['group'],
                        description: $entry['description'],
                        case: $case instanceof BackedEnum ? $case : null,
                        resourceModel: $entry['resource_model'],
                    ),
                    'owner' => ['source' => $entry['source'], 'origin' => $entry['origin']],
                ];
            }

            $bindings = [];
            foreach ($snapshot['policy_bindings'] as $local => $row) {
                $permission = is_array($row['permission']) ? constant($row['permission']['enum'].'::'.$row['permission']['name']) : $row['permission'];

                if ($row['kind'] === 'php' && $row['policy'] !== null && (is_string($permission) || $permission instanceof UnitEnum)) {
                    $bindings[$local] = PolicyBinding::for($permission, $row['policy'], $row['method']);
                } elseif ($row['kind'] === 'gate' && $row['ability'] !== null && (is_string($permission) || $permission instanceof BackedEnum)) {
                    $bindings[$local] = PolicyBinding::gate($permission, $row['ability'], $row['resource_model']);
                } else {
                    return null;
                }
            }

            $catalog = PanelCatalog::fromDecodedSnapshot(
                $snapshot['panel'],
                $snapshot['prefix'],
                $snapshot['dynamic'],
                $snapshot['sources'],
                $permissions,
                $bindings,
                $snapshot['roles'],
            );
        } catch (Throwable) {
            // The file is data written by an earlier build: whatever does not restore is rebuilt from the sources.
            return null;
        }

        return self::encode($catalog) === $snapshot ? $catalog : null;
    }
}
