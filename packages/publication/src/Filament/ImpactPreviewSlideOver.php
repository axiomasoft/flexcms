<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Filament;

use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;

/**
 * Unreleased publication impact drawer summarizing added, updated, removed, and unchanged documents.
 */
final class ImpactPreviewSlideOver
{
    /**
     * @param  array<string, array<string, int>>  $baseDocuments
     * @param  array<string, array<string, int>>  $candidateDocuments
     * @return array{added: int, updated: int, removed: int, unchanged: int, pendingCount: int}
     */
    public static function summarize(array $baseDocuments, array $candidateDocuments): array
    {
        $added = 0;
        $updated = 0;
        $removed = 0;
        $unchanged = 0;

        foreach ($candidateDocuments as $nodeId => $locales) {
            foreach ($locales as $locale => $revision) {
                if (! isset($baseDocuments[$nodeId][$locale])) {
                    $added++;
                } elseif ($baseDocuments[$nodeId][$locale] !== $revision) {
                    $updated++;
                } else {
                    $unchanged++;
                }
            }
        }

        foreach ($baseDocuments as $nodeId => $locales) {
            foreach ($locales as $locale => $_revision) {
                if (! isset($candidateDocuments[$nodeId][$locale])) {
                    $removed++;
                }
            }
        }

        return [
            'added' => $added,
            'updated' => $updated,
            'removed' => $removed,
            'unchanged' => $unchanged,
            'pendingCount' => $added + $updated + $removed,
        ];
    }

    /**
     * @param  ?array{added: int, updated: int, removed: int, unchanged: int, pendingCount: int}  $summary
     */
    public static function make(int $pendingCount = 0, ?array $summary = null): Action
    {
        $description = $summary !== null
            ? sprintf(
                'Added: %d · Updated: %d · Removed: %d · Unchanged: %d',
                $summary['added'],
                $summary['updated'],
                $summary['removed'],
                $summary['unchanged'],
            )
            : ($pendingCount > 0
                ? sprintf('%d unreleased document change(s) ready for publication.', $pendingCount)
                : 'No pending unreleased changes.');

        return Action::make('publication_drawer')
            ->label("Publication ({$pendingCount})")
            ->icon(Heroicon::OutlinedRocketLaunch)
            ->slideOver()
            ->modalHeading("Unreleased changes ({$pendingCount})")
            ->modalDescription($description)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }
}
