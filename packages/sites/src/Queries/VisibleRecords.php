<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Queries;

use CoreX\Access\Exceptions\ExactVisibilityUnavailable;
use CoreX\Access\Laravel\ScopeResolver;
use CoreX\Context\Contracts\Principal;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\Node;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class VisibleRecords
{
    /**
     * @param  Builder<Node>  $query
     * @return Builder<Model>
     */
    public function apply(SiteScope $scope, Principal $principal, Builder $query, string $action): Builder
    {
        if (! app()->bound(SiteScope::class) || ! app(SiteScope::class)->equals($scope)
            || $principal !== SiteUser::fromGuard() || ! Viewer::authenticated($scope)->equals(app(Viewer::class))
            || $query->getQuery()->toSql() !== Node::query()->getQuery()->toSql() || $query->getQuery()->getBindings() !== []
            || $query->getQuery()->getConnection() !== app('db')->connection()) {
            throw new Denied('visibility');
        }
        try {
            $scoped = Node::query()->where($scope->key()->columns());
            /** @var Builder<Model> $base */
            $base = new Builder($scoped->getQuery());
            $base->setModel($scoped->getModel());

            return app(ScopeResolver::class)->apply($base, $principal, SitesModule::NODE, $action);
        } catch (ExactVisibilityUnavailable) {
            throw new Denied('visibility');
        }
    }
}
