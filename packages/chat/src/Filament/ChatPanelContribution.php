<?php

declare(strict_types=1);

namespace FlexCMS\Chat\Filament;

use CoreX\Panels\Contracts\ContributesToPanel;
use CoreX\Panels\Data\PanelContribution;

final class ChatPanelContribution implements ContributesToPanel
{
    public static function contribution(): PanelContribution
    {
        return new PanelContribution(
            moduleId: 'flexcms/chat',
            pages: [
                ChatSpacesPage::class,
            ],
            requiredFeature: 'chat',
        );
    }
}
