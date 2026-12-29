<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Filament;

use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;

final class ImpactPreviewSlideOver
{
    public static function make(int $pendingCount = 0): Action
    {
        return Action::make('publication_drawer')
            ->label("Publication ({$pendingCount})")
            ->icon(Heroicon::OutlinedRocketLaunch)
            ->slideOver()
            ->modalHeading("Unreleased changes ({$pendingCount})")
            ->modalSubmitActionLabel('Publish Release');
    }
}
