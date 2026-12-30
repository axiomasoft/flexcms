<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Filament\Clusters;

use BackedEnum;
use Filament\Clusters\Cluster;
use Filament\Support\Icons\Heroicon;
use FlexCMS\Panels\Enums\AdminNavGroup;
use UnitEnum;

final class PublicationCluster extends Cluster
{
    protected static ?string $slug = 'publication';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRocketLaunch;

    protected static ?int $navigationSort = 30;

    public static function getNavigationGroup(): UnitEnum
    {
        return AdminNavGroup::Content;
    }

    public static function getNavigationLabel(): string
    {
        return 'Publication';
    }
}
