<?php

declare(strict_types=1);

namespace FlexCMS\Forms\Filament;

use CoreX\Panels\Contracts\ContributesToPanel;
use CoreX\Panels\Data\PanelContribution;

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
