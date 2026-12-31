<?php

declare(strict_types=1);

namespace Flex\System\Filament;

use Flex\Panels\Contracts\ContributesToPanel;
use Flex\Panels\Data\PanelContribution;

final class SystemPanelContribution implements ContributesToPanel
{
    public static function contribution(): PanelContribution
    {
        return new PanelContribution(
            moduleId: 'flexcms/system',
            pages: [
                DoctorPage::class,
                UpdatesPage::class,
                RecoveryPage::class,
            ],
        );
    }
}
