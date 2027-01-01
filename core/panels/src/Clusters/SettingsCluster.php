<?php

declare(strict_types=1);

namespace Flex\Panels\Clusters;

use AzGuard\Filament\Concerns\AuthorizesPage;
use BackedEnum;
use Filament\Clusters\Cluster;
use Filament\Support\Icons\Heroicon;
use Flex\Panels\Registries\NavigationRegistry;

final class SettingsCluster extends Cluster
{
    use AuthorizesPage;

    #[\Override]
    protected static ?string $slug = 'settings';

    protected static ?string $azguardKey = 'settings';

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    #[\Override]
    protected static ?int $navigationSort = 50;

    public static function getNavigationGroup(): string
    {
        return NavigationRegistry::GROUP_SYSTEM;
    }

    public static function getNavigationLabel(): string
    {
        return 'Settings';
    }
}
