<?php

declare(strict_types=1);

namespace Flex\Publication\Filament\Clusters;

use AzGuard\Filament\Concerns\AuthorizesPage;
use BackedEnum;
use Filament\Clusters\Cluster;
use Filament\Support\Icons\Heroicon;
use Flex\Panels\Registries\NavigationRegistry;

final class PublicationCluster extends Cluster
{
    use AuthorizesPage;

    #[\Override]
    protected static ?string $slug = 'publication';

    protected static ?string $azguardKey = 'publication';

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRocketLaunch;

    #[\Override]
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
