<?php

declare(strict_types=1);

namespace CoreX\Panels\Search;

use CoreX\Context\ExecutionContext;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\GlobalSearch\Providers\Contracts\GlobalSearchProvider;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class FlexGlobalSearchProvider implements GlobalSearchProvider
{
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

        $activeSiteId = $this->resolveActiveSiteId();

        foreach ($panel->getResources() as $resource) {
            if (! is_subclass_of($resource, Resource::class)) {
                continue;
            }
            if (! $resource::canGloballySearch() || ! $resource::canViewAny()) {
                continue;
            }

            /** @var Builder<Model> $resourceQuery */
            $resourceQuery = $resource::getGlobalSearchEloquentQuery();
            if ($activeSiteId !== null) {
                $model = $resourceQuery->getModel();
                $table = $model->getTable();
                $fillable = $model->getFillable();
                if (in_array('site_id', $fillable, true)) {
                    $resourceQuery->where($table.'.site_id', $activeSiteId);
                }
            }

            $results = $resource::getGlobalSearchResults($trimmed);
            if ($results->isNotEmpty()) {
                $builder->category($resource::getPluralModelLabel(), $results);
            }
        }

        return $builder;
    }

    private function resolveActiveSiteId(): ?string
    {
        if (! function_exists('app') || ! app()->bound(ExecutionContext::class)) {
            return null;
        }

        $ctx = app(ExecutionContext::class);

        return $ctx->scope->scopeId;
    }
}
