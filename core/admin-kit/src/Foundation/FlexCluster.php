<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Foundation;

use Filament\Clusters\Cluster;

abstract class FlexCluster extends Cluster
{
    protected static bool $shouldRegisterNavigation = false;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }
}
