<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use CoreX\Context\ExecutionContext;
use CoreX\Panels\Registry\PanelContributionRegistry;
use CoreX\Panels\Widgets\SafeWidgetBoundary;
use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Publication\Contracts\ReleaseRepository;
use FlexCMS\Sites\SiteScope;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\View as ViewFacade;
use Throwable;

final class SiteOverviewWidget extends SafeWidgetBoundary
{
    public function render(): View
    {
        return $this->renderSafe(function (): View {
            $ctx = $this->resolveContext();
            $siteLabel = $ctx instanceof ExecutionContext ? $ctx->scope->scopeId : '—';
            $localeLabel = $ctx instanceof ExecutionContext ? $ctx->locale : '—';
            $releaseLabel = '—';
            $pagesCount = 0;

            if ($ctx instanceof ExecutionContext && app()->bound(ReleaseRepository::class)) {
                try {
                    $head = app(ReleaseRepository::class)->head($ctx);
                    if ($head->releaseNo !== null) {
                        $releaseLabel = 'r'.$head->releaseNo;
                        $manifest = app(ReleaseRepository::class)->load($ctx, $head);
                        $pagesCount = count($manifest->documents ?? []);
                    }
                } catch (Throwable) {
                    $releaseLabel = '—';
                }
            }

            if ($pagesCount === 0 && app()->bound(SiteScope::class) && app()->bound(DocumentRepository::class)) {
                try {
                    $pagesCount = count(app(DocumentRepository::class)->pageKeys(app(SiteScope::class)));
                } catch (Throwable) {
                    $pagesCount = 0;
                }
            }

            $modulesCount = app()->bound(PanelContributionRegistry::class)
                ? count(app(PanelContributionRegistry::class)->activeContributions())
                : 0;

            return ViewFacade::file(__DIR__.'/../views/filament/widgets/site-overview-widget.blade.php', [
                'siteLabel' => $siteLabel,
                'localeLabel' => $localeLabel,
                'releaseLabel' => $releaseLabel,
                'pagesCount' => $pagesCount,
                'modulesCount' => $modulesCount,
            ]);
        });
    }

    private function resolveContext(): ?ExecutionContext
    {
        if (! app()->bound(ExecutionContext::class)) {
            return null;
        }

        try {
            return app(ExecutionContext::class);
        } catch (Throwable) {
            return null;
        }
    }
}
