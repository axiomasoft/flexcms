<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Filament;

use FlexCMS\Panels\Contracts\ContributesToPanel;
use FlexCMS\Panels\Data\PanelContribution;

final class ExtensionsPanelContribution implements ContributesToPanel
{
    public static function contribution(): PanelContribution
    {
        return new PanelContribution(
            moduleId: 'flexcms/extensions',
            resources: [
                ExtensionResource::class,
            ],
            pages: [
                ExtensionsPage::class,
            ],
        );
    }
}
