<?php

declare(strict_types=1);

namespace Flex\Chat\Filament;

use Flex\Chat\ChatModule;
use Flex\Panels\Contracts\ContributesToPanel;
use Flex\Panels\Data\PanelContribution;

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
