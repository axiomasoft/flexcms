<?php

declare(strict_types=1);

namespace FlexChat\Filament;

use CoreX\Panels\Contracts\ContributesToPanel;
use CoreX\Panels\Data\PanelContribution;
use FlexChat\ChatModule;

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
