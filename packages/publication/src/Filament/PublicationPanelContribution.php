<?php

declare(strict_types=1);

namespace Flex\Publication\Filament;

use Flex\Panels\Contracts\ContributesToPanel;
use Flex\Panels\Data\PanelContribution;
use Flex\Publication\Filament\Clusters\PublicationCluster;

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
