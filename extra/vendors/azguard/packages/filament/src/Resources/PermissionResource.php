<?php

declare(strict_types=1);

namespace AzGuard\Filament\Resources;

use AzGuard\Filament\AzGuardPlugin;
use AzGuard\Filament\Concerns\AuthorizesResource;
use AzGuard\Filament\Resources\PermissionResource\Pages\ListPermissions;
use AzGuard\Panels\Panel;
use AzGuard\Schema\PermissionSchema;
use Filament\Resources\Resource;
use Override;
use Packman\Attributes\Api;
use UnitEnum;

/**
 * Every permission of a managed panel whose database source declares `dynamicPermissions()`. Permissions of enums are
 * shown read-only with their group, description and authority; the dynamic permissions of the chosen tenant are
 * created, renamed, regrouped and deleted with their grants through the permission manager of the panel, as the user
 * who edits.
 *
 * Its permissions are `azguard-permissions.{view_any,view,create,update,delete}` in the guard panel.
 */
#[Api(since: '1.0')]
final class PermissionResource extends Resource
{
    use AuthorizesResource;

    #[Override]
    protected static ?string $slug = 'azguard-permissions';

    #[Override]
    protected static ?string $modelLabel = 'permission';

    #[Override]
    protected static ?string $pluralModelLabel = 'permissions';

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'AzGuard';

    #[Override]
    protected static bool $isGloballySearchable = false;

    #[Override]
    protected static bool $isScopedToTenant = false;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return AzGuardPlugin::resolvedNavigationGroup();
    }

    public static function getNavigationSort(): ?int
    {
        return AzGuardPlugin::resolvedNavigationSort(3);
    }

    public static function getPages(): array
    {
        return ['index' => ListPermissions::route('/')];
    }

    /** Whether the panel keeps dynamic permissions: its writer is declared with `dynamicPermissions()`. */
    public static function keepsDynamicPermissions(Panel $panel): bool
    {
        return $panel->writer()?->dynamicPermissions === true;
    }

    /**
     * A permission as a row of the table.
     *
     * @return array{name: string, domain: string, label: string, group: ?string, description: ?string, authority: string, dynamic: bool, decided_by: ?string}
     */
    public static function row(PermissionSchema $permission): array
    {
        $local = $permission->key->local();

        return [
            'name' => $local,
            'domain' => explode('.', $local, 2)[0],
            'label' => $permission->label,
            'group' => $permission->resourceGroup,
            'description' => $permission->description,
            'authority' => $permission->authority->value,
            'dynamic' => $permission->dynamic,
            'decided_by' => $permission->decidedBy,
        ];
    }
}
