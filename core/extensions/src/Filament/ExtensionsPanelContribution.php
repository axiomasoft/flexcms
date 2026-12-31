<?php

declare(strict_types=1);

namespace Flex\Extensions\Filament;

use Flex\Panels\Contracts\ContributesToPanel;
use Flex\Panels\Data\PanelContribution;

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
