<?php

declare(strict_types=1);

namespace Flex\Panels\Clusters;

use AzGuard\Filament\Concerns\AuthorizesPage;
use BackedEnum;
use Filament\Clusters\Cluster;
use Filament\Support\Icons\Heroicon;
use Flex\Panels\Registries\NavigationRegistry;

final class DeveloperCluster extends Cluster
{
    use AuthorizesPage;

    #[\Override]
    protected static ?string $slug = 'developer';

    protected static ?string $azguardKey = 'developer';

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    #[\Override]
    protected static ?int $navigationSort = 60;

    public static function getNavigationGroup(): string
    {
        return NavigationRegistry::GROUP_SYSTEM;
    }

    public static function getNavigationLabel(): string
    {
        return 'Developer';
    }
}
