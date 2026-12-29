<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Filament;

use CoreX\Panels\Contracts\ContributesToPanel;
use CoreX\Panels\Data\PanelContribution;

final class StorefrontPanelContribution implements ContributesToPanel
{
    public static function contribution(): PanelContribution
    {
        return new PanelContribution(
            moduleId: 'flexstore/storefront',
            pages: [
                StoreCatalogPage::class,
                StoreOrdersPage::class,
            ],
            requiredFeature: 'store',
        );
    }
}
