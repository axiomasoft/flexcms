<?php

declare(strict_types=1);

namespace FlexStore\Core\Filament;

use CoreX\Panels\Contracts\ContributesToPanel;
use CoreX\Panels\Data\PanelContribution;

final class StoreCorePanelContribution implements ContributesToPanel
{
    public static function contribution(): PanelContribution
    {
        return new PanelContribution(
            moduleId: 'flexstore/store-core',
            resources: [
                CatalogResource::class,
                OrderResource::class,
            ],
            requiredFeature: 'store',
        );
    }
}
