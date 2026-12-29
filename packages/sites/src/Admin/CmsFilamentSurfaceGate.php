<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Admin;

use Closure;
use Filament\Pages\Page;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource as FilamentResource;
use Filament\Widgets\Widget;
use FlexCMS\Sites\Access\SiteAccessGuard;
use FlexCMS\Sites\Admin\Contracts\RequiresSiteRight;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Contracts\SiteScopedModel;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Packman\Filament\Contracts\FilamentPanelPlugin;
use Packman\Filament\Contracts\FilamentSurfaceGate;
use Throwable;
use UnitEnum;

/**
 * Fail-closed Packman `FilamentSurfaceGate` backed by FlexCMS `SiteScope`
 * and `SiteAccessGuard`.
 */
final readonly class CmsFilamentSurfaceGate implements FilamentSurfaceGate
{
    public function __construct(
        private ?SiteAccessGuard $guard = null,
    ) {}

    /**
     * @param  class-string<FilamentResource>  $resource
     */
    public function authorizeResource(
        string $resource,
        string|UnitEnum $action,
        ?Model $record,
        FilamentPanelPlugin $plugin,
    ): Response {
        $ability = $action instanceof UnitEnum ? strtolower($action->name) : $action;
        $right = is_a($resource, RequiresSiteRight::class, true) ? $resource::siteRight() : $ability;

        return $this->checkSiteRight($right);
    }

    /**
     * @param  class-string<RelationManager>  $relationManager
     * @param  (Closure(): Response)|null  $otherwise
     */
    public function authorizeRelationManager(
        string $relationManager,
        string|UnitEnum $action,
        ?Model $record,
        FilamentPanelPlugin $plugin,
        ?Closure $otherwise = null,
    ): Response {
        $ability = $action instanceof UnitEnum ? strtolower($action->name) : $action;
        $right = is_a($relationManager, RequiresSiteRight::class, true) ? $relationManager::siteRight() : $ability;

        return $this->checkSiteRight($right);
    }

    /**
     * @param  class-string<Page>  $page
     * @param  (Closure(): Response)|null  $otherwise
     */
    public function authorizePage(
        string $page,
        FilamentPanelPlugin $plugin,
        ?Closure $otherwise = null,
    ): Response {
        $right = is_a($page, RequiresSiteRight::class, true) ? $page::siteRight() : 'panel';

        return $this->checkSiteRight($right);
    }

    /**
     * @param  class-string<Widget>  $widget
     * @param  (Closure(): Response)|null  $otherwise
     */
    public function authorizeWidget(
        string $widget,
        FilamentPanelPlugin $plugin,
        ?Closure $otherwise = null,
    ): Response {
        $right = is_a($widget, RequiresSiteRight::class, true) ? $widget::siteRight() : 'panel';

        return $this->checkSiteRight($right);
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<FilamentResource>  $resource
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function scopeVisibleQuery(
        string $resource,
        Builder $query,
        FilamentPanelPlugin $plugin,
    ): Builder {
        $scope = $this->activeScope();
        if (! $scope instanceof SiteScope) {
            $query->getQuery()->whereRaw('1 = 0');

            return $query;
        }

        $model = $query->getModel();
        if ($model instanceof SiteScopedModel) {
            $query->where($model->qualifyColumn($model->siteIdColumn()), '=', $scope->siteId);

            return $query;
        }

        if (in_array('site_id', $model->getFillable(), true)
            || $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), 'site_id')) {
            $query->where($model->qualifyColumn('site_id'), '=', $scope->siteId);

            return $query;
        }

        // Fail closed when a resource model has no verified site_id scoping column.
        $query->getQuery()->whereRaw('1 = 0');

        return $query;
    }

    /**
     * @param  array<mixed>  $arguments
     */
    public function beforeGate(
        ?object $user,
        string $ability,
        array $arguments,
        FilamentPanelPlugin $plugin,
    ): ?bool {
        if (! $plugin->isEnforced()) {
            return null;
        }

        if (! $user instanceof SiteUser || ! $this->activeScope() instanceof SiteScope) {
            return false;
        }

        return null;
    }

    /**
     * @param  class-string  $relationManager
     */
    public function resolveRelationAbility(
        string $relationManager,
        FilamentPanelPlugin $plugin,
    ): ?string {
        return is_a($relationManager, RequiresSiteRight::class, true)
            ? $relationManager::siteRight()
            : null;
    }

    public function canExport(FilamentPanelPlugin $plugin): bool
    {
        return $this->checkSiteRight('panel')->allowed();
    }

    private function checkSiteRight(string $right): Response
    {
        $scope = $this->activeScope();
        if (! $scope instanceof SiteScope) {
            return Response::deny('Missing active site scope.', 'site_scope_missing')->withStatus(403);
        }

        $user = $this->activeUser();
        if (! $user instanceof SiteUser) {
            return Response::deny('Authentication required.', 'authentication_required')->withStatus(403);
        }

        if ($user->scope->installationId !== $scope->installationId || $user->scope->siteId !== $scope->siteId) {
            return Response::deny('Cross-site access denied.', 'tenant_mismatch')->withStatus(403);
        }

        try {
            $guard = $this->guard ?? app(SiteAccessGuard::class);
            if (! $guard->allowed($user, $right, SitesModule::NODE)) {
                return Response::deny('Insufficient site permission.', 'forbidden')->withStatus(403);
            }

            return Response::allow();
        } catch (Throwable) {
            return Response::deny('Authorization unavailable.', 'forbidden')->withStatus(403);
        }
    }

    private function activeScope(): ?SiteScope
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

    private function activeUser(): ?object
    {
        try {
            return SiteUser::fromGuard();
        } catch (Throwable) {
            return null;
        }
    }
}
