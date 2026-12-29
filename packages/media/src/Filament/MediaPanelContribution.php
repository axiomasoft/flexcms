<?php

declare(strict_types=1);

namespace FlexCMS\Media\Filament;

use CoreX\Panels\Contracts\ContributesToPanel;
use CoreX\Panels\Data\PanelContribution;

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
