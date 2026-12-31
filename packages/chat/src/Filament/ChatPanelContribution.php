<?php

declare(strict_types=1);

namespace FlexCMS\Chat\Filament;

use FlexCMS\Chat\ChatModule;
use FlexCMS\Panels\Contracts\ContributesToPanel;
use FlexCMS\Panels\Data\PanelContribution;

final class ChatPanelContribution implements ContributesToPanel
{
    public static function contribution(): PanelContribution
    {
        return new PanelContribution(
            moduleId: ChatModule::NAME,
            resources: [
                ChatSpaceResource::class,
            ],
            requiredFeature: 'chat',
        );
    }
}
