<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Filament;

use FlexCMS\Panels\Contracts\ContributesToPanel;
use FlexCMS\Panels\Data\PanelContribution;
use FlexCMS\Publication\Filament\Clusters\PublicationCluster;

final class PublicationPanelContribution implements ContributesToPanel
{
    public static function contribution(): PanelContribution
    {
        return new PanelContribution(
            moduleId: 'flexcms/publication',
            resources: [
                RedirectResource::class,
            ],
            pages: [
                PublicationPage::class,
                RedirectsPage::class,
            ],
            clusters: [
                PublicationCluster::class,
            ],
        );
    }
}
