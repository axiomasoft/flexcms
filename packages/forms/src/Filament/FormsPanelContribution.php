<?php

declare(strict_types=1);

namespace FlexCMS\Forms\Filament;

use FlexCMS\Panels\Contracts\ContributesToPanel;
use FlexCMS\Panels\Data\PanelContribution;

final class FormsPanelContribution implements ContributesToPanel
{
    public static function contribution(): PanelContribution
    {
        return new PanelContribution(
            moduleId: 'flexcms/forms',
            resources: [
                FormResource::class,
                SubmissionResource::class,
            ],
            requiredFeature: 'forms',
        );
    }
}
