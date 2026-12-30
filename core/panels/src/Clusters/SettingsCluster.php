<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Clusters;

use BackedEnum;
use Filament\Clusters\Cluster;
use Filament\Support\Icons\Heroicon;
use FlexCMS\Panels\Registries\NavigationRegistry;

final class SettingsCluster extends Cluster
{
    protected static ?string $slug = 'settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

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
