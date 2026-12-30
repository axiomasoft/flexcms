<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Filament\Clusters;

use BackedEnum;
use Filament\Clusters\Cluster;
use Filament\Support\Icons\Heroicon;
use FlexCMS\Panels\Registries\NavigationRegistry;

final class PublicationCluster extends Cluster
{
    protected static ?string $slug = 'publication';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRocketLaunch;

    protected static ?int $navigationSort = 30;

    public static function getNavigationGroup(): string
    {
        return NavigationRegistry::GROUP_CONTENT;
    }

    public static function getNavigationLabel(): string
    {
        return 'Publication';
    }
}
