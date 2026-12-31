<?php

declare(strict_types=1);

namespace Flex\Forms\Filament;

use Flex\Panels\Contracts\ContributesToPanel;
use Flex\Panels\Data\PanelContribution;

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
