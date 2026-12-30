<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Security;

use Closure;
use FlexCMS\Panels\Registry\PanelContributionRegistry;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Packman\Filament\Contracts\FilamentPanelPlugin;
use Packman\Filament\Contracts\FilamentSurfaceGate;
use UnitEnum;

/**
 * Decorates the bound {@see FilamentSurfaceGate} (typically `AzGuardFilamentSurfaceGate`) to enforce
 * dynamic module feature flags inside `canAccess()` / `canViewAny()` / `canView()` at runtime —
 * allowing all installed routes to be compiled into `route:cache` safely without weakening AzGuard RBAC.
 */
final readonly class FeatureGatedFilamentSurfaceGate implements FilamentSurfaceGate
{
    public function __construct(
        private FilamentSurfaceGate $inner,
        private PanelContributionRegistry $registry,
    ) {}

    public function inner(): FilamentSurfaceGate
    {
        return $this->inner;
    }

    public function authorizeResource(
        string $resource,
        string|UnitEnum $action,
        ?Model $record,
        FilamentPanelPlugin $plugin,
    ): Response {
        if (! $this->registry->isSurfaceFeatureEnabled($resource, $plugin->getGuardPanel())) {
            return Response::deny('feature_disabled')->withStatus(403);
        }

        return $this->inner->authorizeResource($resource, $action, $record, $plugin);
    }

    public function authorizeRelationManager(
        string $relationManager,
        string|UnitEnum $action,
        ?Model $record,
        FilamentPanelPlugin $plugin,
        ?Closure $otherwise = null,
    ): Response {
        return $this->inner->authorizeRelationManager($relationManager, $action, $record, $plugin, $otherwise);
    }

    public function authorizePage(
        string $page,
        FilamentPanelPlugin $plugin,
        ?Closure $otherwise = null,
    ): Response {
        if (! $this->registry->isSurfaceFeatureEnabled($page, $plugin->getGuardPanel())) {
            return Response::deny('feature_disabled')->withStatus(403);
        }

        return $this->inner->authorizePage($page, $plugin, $otherwise);
    }

    public function authorizeWidget(
        string $widget,
        FilamentPanelPlugin $plugin,
        ?Closure $otherwise = null,
    ): Response {
        if (! $this->registry->isSurfaceFeatureEnabled($widget, $plugin->getGuardPanel())) {
            return Response::deny('feature_disabled')->withStatus(403);
        }

        return $this->inner->authorizeWidget($widget, $plugin, $otherwise);
    }

    public function scopeVisibleQuery(
        string $resource,
        Builder $query,
        FilamentPanelPlugin $plugin,
    ): Builder {
        return $this->inner->scopeVisibleQuery($resource, $query, $plugin);
    }

    public function beforeGate(
        ?object $user,
        string $ability,
        array $arguments,
        FilamentPanelPlugin $plugin,
    ): ?bool {
        return $this->inner->beforeGate($user, $ability, $arguments, $plugin);
    }

    public function resolveRelationAbility(
        string $relationManager,
        FilamentPanelPlugin $plugin,
    ): ?string {
        return $this->inner->resolveRelationAbility($relationManager, $plugin);
    }

    public function canExport(FilamentPanelPlugin $plugin): bool
    {
        return $this->inner->canExport($plugin);
    }
}
