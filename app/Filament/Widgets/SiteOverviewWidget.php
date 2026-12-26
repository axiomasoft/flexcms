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

        if ($scope instanceof SiteScope && app()->bound(GenerationRepository::class)) {
            try {
                $head = app(GenerationRepository::class)->head($scope);
                if ($head->generation !== null) {
                    $generation = 'g'.$head->generation;
                    $manifest = app(GenerationRepository::class)->load($scope, $head);
                    $pagesCount = count($manifest->nodes ?? []);
                }
            } catch (Throwable) {
                $generation = '—';
            }
        }

        if ($pagesCount === 0 && $scope instanceof SiteScope && app()->bound(DocumentRepository::class)) {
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
            Stat::make(self::trans('admin.nav.site'), $scope instanceof SiteScope ? $scope->siteId : '—')
                ->description($scope instanceof SiteScope ? self::trans('admin.common.labels.locale').': '.$scope->locale : null)
                ->icon(Heroicon::OutlinedGlobeAlt),
            Stat::make(self::trans('admin.publication.generation'), $generation)
                ->description(self::trans('admin.publication.current'))
                ->icon(Heroicon::OutlinedRocketLaunch),
            Stat::make(self::trans('admin.dashboard.stats.published_pages'), (string) $pagesCount)
                ->icon(Heroicon::OutlinedDocumentText),
            Stat::make(self::trans('admin.extensions.plural_label'), (string) $modulesCount)
                ->icon(Heroicon::OutlinedPuzzlePiece),
        ];
    }

    private function resolveScope(): ?SiteScope
    {
        if (! app()->bound(SiteScope::class)) {
            return null;
        }

        try {
            return app(SiteScope::class);
        } catch (Throwable) {
            return null;
        }
    }

    private static function trans(string $key): string
    {
        $value = __($key);

        return is_string($value) ? $value : $key;
    }
}
