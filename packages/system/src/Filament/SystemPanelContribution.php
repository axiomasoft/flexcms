<?php

declare(strict_types=1);

namespace FlexCMS\System\Filament;

use CoreX\Panels\Contracts\ContributesToPanel;
use CoreX\Panels\Data\PanelContribution;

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
