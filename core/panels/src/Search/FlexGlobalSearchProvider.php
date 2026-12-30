<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Search;

use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\GlobalSearch\Providers\Contracts\GlobalSearchProvider;
use Filament\Panel;
use Filament\Resources\Resource;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Panels\Pages\SettingsOverviewPage;
use FlexCMS\Panels\Registries\SearchProviderRegistry;
use FlexCMS\Panels\Registry\PanelContributionRegistry;
use Illuminate\Contracts\Auth\Access\Authorizable;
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
            $user = $this->resolveAuthenticatedUser($panel);
            $permissionChecker = static fn (string $permission): bool => $user instanceof Authorizable && $user->can($permission);

            $grouped = app(SearchProviderRegistry::class)->search(
                $trimmed,
                $activeContext,
                self::MAX_RESULTS_PER_RESOURCE,
                $permissionChecker,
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

        $settingsResults = $this->searchSettings($trimmed);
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

        if ($ctx instanceof ExecutionContext) {
            $fillable = $model->getFillable();
            if (in_array('installation_id', $fillable, true) && $ctx->installationId !== '') {
                $baseQuery->where($table.'.installation_id', '=', $ctx->installationId);
            }

            $scopeColumn = 'site_id';
            $scopeId = $ctx->scope->scopeId;
            if (method_exists($resource, 'scopeColumn') && method_exists($resource, 'scopeId')) {
                $customColumn = $resource::scopeColumn();
                $customScopeId = $resource::scopeId($ctx);
                if (is_string($customColumn) && $customColumn !== '') {
                    $scopeColumn = $customColumn;
                }
                if (is_string($customScopeId)) {
                    $scopeId = $customScopeId;
                }
            }

            if (in_array($scopeColumn, $fillable, true) && $scopeId !== '') {
                $baseQuery->where($table.'.'.$scopeColumn, '=', $scopeId);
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

        $baseQuery->where(static function (\Illuminate\Database\Query\Builder $sub) use ($safeColumns, $table, $search): void {
            foreach ($safeColumns as $idx => $attribute) {
                $column = $table.'.'.$attribute;
                if ($idx === 0) {
                    $sub->whereLike($column, '%'.$search.'%', caseSensitive: false);
                } else {
                    $sub->orWhereLike($column, '%'.$search.'%', caseSensitive: false);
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
    private function searchSettings(string $search): Collection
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

        foreach ($registry->searchSettings($search) as $setting) {
            $matches[] = new GlobalSearchResult(
                title: $setting->label,
                url: '/admin/settings?search='.rawurlencode($setting->key),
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
            $matches[] = new GlobalSearchResult(
                title: 'Settings Overview',
                url: '/admin/settings',
                details: ['Section' => 'Platform Settings'],
            );
        }

        return new Collection($matches);
    }

    private function resolveAuthenticatedUser(Panel $panel): ?Authorizable
    {
        if (! function_exists('app') || ! app()->bound('auth')) {
            return null;
        }

        $user = $panel->auth()->user();

        return $user instanceof Authorizable ? $user : null;
    }

    private function resolveActiveContext(): ?ExecutionContext
    {
        if (! function_exists('app') || ! app()->bound(ExecutionContext::class)) {
            return null;
        }

        return app(ExecutionContext::class);
    }
}
