<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Queries;

use CoreX\Access\Exceptions\ExactVisibilityUnavailable;
use CoreX\Access\Laravel\ScopeResolver;
use CoreX\Context\Contracts\Principal;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\Node;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\Eloquent\Builder;

final class VisibleRecords
{
    public function apply(SiteScope $scope, Principal $principal, Builder $query, string $action): Builder
    {
        if (! app()->bound(SiteScope::class) || app(SiteScope::class) != $scope
            || $principal !== auth()->user() || Viewer::authenticated($scope) != app(Viewer::class)
            || ! $query->getModel() instanceof Node || ! in_array($action, ['read', 'write', 'preview'], true)
            || $query->getQuery()->toSql() !== Node::query()->getQuery()->toSql() || $query->getQuery()->getBindings() !== []
            || $query->getQuery()->getConnection() !== app('db')->connection()) {
            throw new Denied('visibility');
        }
        try {
            return app(ScopeResolver::class)->apply(Node::query()->where($scope->key()->columns()), $principal, SitesModule::NODE, $action);
        } catch (ExactVisibilityUnavailable) {
            throw new Denied('visibility');
        }
    }
}
