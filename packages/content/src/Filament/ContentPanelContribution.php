<?php

declare(strict_types=1);

namespace FlexCMS\Content\Filament;

use FlexCMS\Panels\Contracts\ContributesToPanel;
use FlexCMS\Panels\Data\PanelContribution;

final class ContentPanelContribution implements ContributesToPanel
{
    public static function contribution(): PanelContribution
    {
        return new PanelContribution(
            moduleId: 'flexcms/content',
            resources: [
                PageResource::class,
            ],
            pages: [
                PagesPage::class,
                PageEditorPage::class,
                MenusPage::class,
                SectionsPage::class,
                BlueprintsPage::class,
            ],
        );
    }
}
