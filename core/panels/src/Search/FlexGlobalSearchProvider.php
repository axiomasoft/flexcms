<?php

declare(strict_types=1);

namespace Flex\Panels\Search;

use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\GlobalSearch\Providers\Contracts\GlobalSearchProvider;
use Filament\Resources\Resource;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Panels\Data\NavTarget;
use Flex\Panels\Pages\SettingsOverviewPage;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Panels\Registries\SearchProviderRegistry;
use Flex\Panels\Security\PanelPermissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Scope-agnostic global Spotlight (`Cmd+K`) provider for Filament 5.
 *
 * Strictly executes resource queries filtered by the active {@see ExecutionContext}
 * using separate `scopeColumn()` / `scopeId()` hooks before SQL execution, queries
 * registered {@see SearchProviderRegistry} providers, and surfaces matching Settings entries.
 */
final class FlexGlobalSearchProvider implements GlobalSearchProvider
{
    public const int MAX_RESULTS_PER_RESOURCE = 50;

    public static function escapeLikePattern(string $value): string
    {
        return strtr($value, [
            '\\' => '\\\\',
            '%' => '\\%',
            '_' => '\\_',
        ]);
    }

    public function getResults(string $query): ?GlobalSearchResults
    {
        $trimmed = trim($query);
        if ($trimmed === '') {
            return null;
        }

        $builder = GlobalSearchResults::make();
        $panel = Filament::getCurrentOrDefaultPanel();
        if ($panel === null) {
            return $builder;
        }

        $activeContext = $this->resolveActiveContext();

        foreach ($panel->getResources() as $resource) {
            if (! is_subclass_of($resource, Resource::class)) {
                continue;
            }
            if (! $resource::canGloballySearch() || ! $resource::canViewAny()) {
                continue;
            }

            $results = $this->searchScopedResource($resource, $trimmed, $activeContext);
            if ($results->isNotEmpty()) {
                $builder->category($resource::getPluralModelLabel(), $results);
            }
        }

        if ($activeContext instanceof ExecutionContext && function_exists('app') && app()->bound(SearchProviderRegistry::class)) {

            $grouped = app(SearchProviderRegistry::class)->search(
                $trimmed,
                $activeContext,
                self::MAX_RESULTS_PER_RESOURCE,
                PanelPermissions::allows(...),
            );
            foreach ($grouped as $category => $items) {
                $mapped = [];
                foreach ($items as $item) {
                    $mapped[] = new GlobalSearchResult(
                        title: $item->title,
                        url: $item->url,
                        details: $item->details,
                    );
                }
                if ($mapped !== []) {
                    $builder->category($category, new Collection($mapped));
                }
            }
        }

        $settingsResults = $this->searchSettings($trimmed, $panel->getId());
        if ($settingsResults->isNotEmpty()) {
            $builder->category('Settings', $settingsResults);
        }

        return $builder;
    }

    /**
     * @param  class-string<resource>  $resource
     * @return Collection<int, GlobalSearchResult>
     */
    private function searchScopedResource(string $resource, string $search, ?ExecutionContext $ctx): Collection
    {
        $searchableAttributes = $resource::getGloballySearchableAttributes();
        if ($searchableAttributes === []) {
            /** @var Collection<int, GlobalSearchResult> $empty */
            $empty = new Collection;

            return $empty;
        }

        /** @var Builder<Model> $resourceQuery */
        $resourceQuery = $resource::getGlobalSearchEloquentQuery();
        $model = $resourceQuery->getModel();
        $table = $model->getTable();
        $baseQuery = $resourceQuery->getQuery();

        if (method_exists($resource, 'applyActiveScope')) {
            $resource::applyActiveScope($resourceQuery, $ctx);
        } elseif ($ctx instanceof ExecutionContext) {
            // Resources outside `ScopesToActiveScope` declare no scope columns, so infer them from the model.
            foreach (['installation_id' => $ctx->installationId, 'site_id' => $ctx->scope->scopeId] as $column => $value) {
                if ($value !== '' && $model->isFillable($column)) {
                    $baseQuery->where($table.'.'.$column, '=', $value);
                }
            }
        }

        $safeColumns = array_values(array_filter(
            $searchableAttributes,
            static fn (string $attribute): bool => $attribute !== '' && preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $attribute) === 1,
        ));
        if ($safeColumns === []) {
            /** @var Collection<int, GlobalSearchResult> $empty */
            $empty = new Collection;

            return $empty;
        }

        $pattern = '%'.self::escapeLikePattern($search).'%';
        $baseQuery->where(static function (\Illuminate\Database\Query\Builder $sub) use ($safeColumns, $table, $pattern): void {
            foreach ($safeColumns as $idx => $attribute) {
                $column = $table.'.'.$attribute;
                if ($idx === 0) {
                    $sub->whereLike($column, $pattern, caseSensitive: false);
                } else {
                    $sub->orWhereLike($column, $pattern, caseSensitive: false);
                }
            }
        });

        $baseQuery->limit(self::MAX_RESULTS_PER_RESOURCE);

        /** @var list<GlobalSearchResult> $results */
        $results = [];
        foreach ($resourceQuery->get() as $record) {
            $url = $resource::getGlobalSearchResultUrl($record);
            if (! is_string($url) || $url === '') {
                continue;
            }

            $results[] = new GlobalSearchResult(
                title: $resource::getGlobalSearchResultTitle($record),
                url: $url,
                details: $resource::getGlobalSearchResultDetails($record),
                actions: $resource::getGlobalSearchResultActions($record),
            );
        }

        return new Collection($results);
    }

    /**
     * @return Collection<int, GlobalSearchResult>
     */
    private function searchSettings(string $search, string $panelId): Collection
    {
        if (! function_exists('app') || ! app()->bound(PanelContributionRegistry::class)) {
            /** @var Collection<int, GlobalSearchResult> $empty */
            $empty = new Collection;

            return $empty;
        }

        $registry = app(PanelContributionRegistry::class);
        $needle = mb_strtolower($search);
        /** @var list<GlobalSearchResult> $matches */
        $matches = [];

        foreach ($registry->searchSettings($search, $panelId) as $setting) {
            $url = $this->resolveNavTargetUrl($setting->resolveTarget(), $panelId);
            if ($url === null || $url === '') {
                continue;
            }
            $matches[] = new GlobalSearchResult(
                title: $setting->label,
                url: $url,
                details: [
                    'Category' => $setting->categoryLabel(),
                    'Key' => $setting->key,
                ],
            );
            if (count($matches) >= 10) {
                break;
            }
        }

        if ($matches === [] && str_contains('settings', $needle) && class_exists(SettingsOverviewPage::class)) {
            $overviewUrl = $this->resolveNavTargetUrl(NavTarget::page(SettingsOverviewPage::class), $panelId);
            if ($overviewUrl !== null && $overviewUrl !== '') {
                $matches[] = new GlobalSearchResult(
                    title: 'Settings Overview',
                    url: $overviewUrl,
                    details: ['Section' => 'Platform Settings'],
                );
            }
        }

        return new Collection($matches);
    }

    private function resolveNavTargetUrl(NavTarget $target, string $panelId): ?string
    {
        try {
            return $target->resolveUrl($panelId);
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolveActiveContext(): ?ExecutionContext
    {
        if (! function_exists('app') || ! app()->bound(ExecutionContext::class)) {
            return null;
        }

        return app(ExecutionContext::class);
    }
}
