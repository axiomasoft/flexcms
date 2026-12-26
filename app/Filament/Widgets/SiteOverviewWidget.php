<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Sites\Admin\AdminPanelPluginRegistry;
use FlexCMS\Sites\Admin\Contracts\RequiresSiteRight;
use FlexCMS\Sites\SiteScope;
use Packman\Filament\Concerns\Authorization\AuthorizesWidget;
use Throwable;

final class SiteOverviewWidget extends StatsOverviewWidget implements RequiresSiteRight
{
    use AuthorizesWidget;

    public static function siteRight(): string
    {
        return 'panel';
    }

    /** @return list<Stat> */
    protected function getStats(): array
    {
        $scope = $this->resolveScope();
        $generation = '—';
        $pagesCount = 0;

        if ($scope !== null && app()->bound(GenerationRepository::class)) {
            try {
                $head = app(GenerationRepository::class)->head($scope);
                if ($head->generation !== null) {
                    $generation = 'g'.$head->generation;
                    $manifest = app(GenerationRepository::class)->load($scope, $head);
                    $pagesCount = count($manifest?->nodes ?? []);
                }
            } catch (Throwable) {
                $generation = '—';
            }
        }

        if ($pagesCount === 0 && $scope !== null && app()->bound(DocumentRepository::class)) {
            try {
                $pagesCount = count(app(DocumentRepository::class)->pageKeys($scope));
            } catch (Throwable) {
                $pagesCount = 0;
            }
        }

        $modulesCount = app()->bound(AdminPanelPluginRegistry::class)
            ? count(app(AdminPanelPluginRegistry::class)->pluginIds('admin'))
            : 0;

        return [
            Stat::make(__('admin.nav.site'), $scope?->siteId ?? '—')
                ->description($scope !== null ? __('admin.common.labels.locale').': '.$scope->locale : null)
                ->icon(Heroicon::OutlinedGlobeAlt),
            Stat::make(__('admin.publication.generation'), $generation)
                ->description(__('admin.publication.current'))
                ->icon(Heroicon::OutlinedRocketLaunch),
            Stat::make(__('admin.dashboard.stats.published_pages'), (string) $pagesCount)
                ->icon(Heroicon::OutlinedDocumentText),
            Stat::make(__('admin.extensions.plural_label'), (string) $modulesCount)
                ->icon(Heroicon::OutlinedPuzzlePiece),
        ];
    }

    private function resolveScope(): ?SiteScope
    {
        if (! app()->bound(SiteScope::class)) {
            return null;
        }

        try {
            $scope = app(SiteScope::class);

            return $scope instanceof SiteScope ? $scope : null;
        } catch (Throwable) {
            return null;
        }
    }
}
