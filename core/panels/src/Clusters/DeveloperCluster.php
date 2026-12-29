<?php

declare(strict_types=1);

namespace CoreX\Panels\Clusters;

use BackedEnum;
use CoreX\Panels\Enums\AdminNavGroup;
use Filament\Clusters\Cluster;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

final class DeveloperCluster extends Cluster
{
    protected static ?string $slug = 'developer';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    protected static ?int $navigationSort = 60;

    public static function getNavigationGroup(): UnitEnum
    {
        return AdminNavGroup::System;
    }

    public static function getNavigationLabel(): string
    {
        return 'Developer';
    }
}
