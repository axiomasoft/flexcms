<?php

declare(strict_types=1);

namespace Flex\Media\Filament;

use Flex\Panels\Contracts\ContributesToPanel;
use Flex\Panels\Data\PanelContribution;

final class MediaPanelContribution implements ContributesToPanel
{
    public static function contribution(): PanelContribution
    {
        return new PanelContribution(
            moduleId: 'flexcms/media',
            pages: [
                MediaLibraryPage::class,
            ],
        );
    }
}
