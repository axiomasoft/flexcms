<?php

declare(strict_types=1);

namespace CoreX\Panels\Clusters;

use BackedEnum;
use CoreX\Panels\Enums\AdminNavGroup;
use Filament\Clusters\Cluster;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

final class SettingsCluster extends Cluster
{
    protected static ?string $slug = 'settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 50;

    public static function getNavigationGroup(): UnitEnum
    {
        return AdminNavGroup::System;
    }

    public static function getNavigationLabel(): string
    {
        return 'Settings';
    }
}
