<?php

declare(strict_types=1);

namespace FlexCMS\Media\Filament;

use FlexCMS\Panels\Contracts\ContributesToPanel;
use FlexCMS\Panels\Data\PanelContribution;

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
