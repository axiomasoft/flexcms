<?php

declare(strict_types=1);

namespace Flex\Content\Models;

use Flex\Site\Models\Site;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Site identifiers are unique only within an installation.
 *
 * @extends BelongsTo<Site, Document>
 */
final class DocumentSite extends BelongsTo
{
    #[\Override]
    public function addConstraints(): void
    {
        if (! self::$constraints) {
            return;
        }

        $installation = $this->child->getRawOriginal('installation_id');
        if (! Str::isUuid($installation)) {
            $this->query->getQuery()->whereRaw('1 = 0');

            return;
        }

        parent::addConstraints();
        $this->query->where($this->related->qualifyColumn('installation_id'), $installation);
    }

    #[\Override]
    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*']): Builder
    {
        $query = parent::getRelationExistenceQuery($query, $parentQuery, $columns);
        $query->getQuery()->whereColumn($query->qualifyColumn('installation_id'), $parentQuery->qualifyColumn('installation_id'));

        return $query;
    }

    #[\Override]
    public function addEagerConstraints(array $models): void
    {
        $sites = [];
        foreach ($models as $model) {
            $installation = $model->getRawOriginal('installation_id');
            if (Str::isUuid($installation) && Str::isUuid($model->site_id)) {
                $sites[$installation][$model->site_id] = $model->site_id;
            }
        }

        if ($sites === []) {
            $this->eagerKeysWereEmpty = true;

            return;
        }

        $this->query->where(static function (Builder $query) use ($sites): void {
            foreach ($sites as $installation => $ids) {
                $query->orWhere(static function (Builder $group) use ($installation, $ids): void {
                    $group->getQuery()->where($group->qualifyColumn('installation_id'), $installation)
                        ->whereIn($group->qualifyColumn('site_id'), $ids);
                });
            }
        });
    }

    #[\Override]
    public function match(array $models, Collection $results, $relation): array
    {
        $sites = [];
        foreach ($results as $site) {
            $sites[$site->installation_id][$site->site_id] = $site;
        }
        foreach ($models as $model) {
            $model->setRelation($relation, $sites[$model->getRawOriginal('installation_id')][$model->site_id] ?? null);
        }

        return $models;
    }
}
