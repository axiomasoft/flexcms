<?php

declare(strict_types=1);

namespace AzGuard\Filament\Authorization;

use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Facades\AzGuard;
use AzGuard\Filament\AzGuardPlugin;
use AzGuard\Filament\Internal\Authorization\FilamentContext;
use AzGuard\Filament\Laravel\Registrars\AzGuardFilamentConfigurationRegistrar;
use AzGuard\Panels\Reads;
use Closure;
use Filament\Pages\Page;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource as FilamentResource;
use Filament\Widgets\Widget;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Api;
use Packman\Filament\Contracts\FilamentPanelPlugin;
use Packman\Filament\Contracts\FilamentSurfaceGate;
use Throwable;
use UnitEnum;

use function Filament\get_authorization_response;

/**
 * Packman `FilamentSurfaceGate` implementation backed by AzGuard's fail-closed `FilamentGate`.
 */
#[Api(since: '1.0')]
final readonly class AzGuardFilamentSurfaceGate implements FilamentSurfaceGate
{
    /**
     * @param  class-string<FilamentResource>  $resource
     */
    public function authorizeResource(
        string $resource,
        string|UnitEnum $action,
        ?Model $record,
        FilamentPanelPlugin $plugin,
    ): Response {
        $filament = static function () use ($resource, $action, $record): Response {
            if ($resource::shouldSkipAuthorization()) {
                return Response::allow();
            }

            return get_authorization_response($action, $record ?? $resource::getModel(), $resource::shouldCheckPolicyExistence());
        };
        $context = FilamentContext::forAzGuardSurface($plugin);

        if ($context !== null) {
            return $context->authorizeResource($resource, $action, $record, $filament);
        }

        $fallback = $this->fallback();

        return $fallback !== null
            ? $fallback->authorizeResource($resource, $action, $record, $plugin)
            : $filament();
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
        $context = FilamentContext::forAzGuardSurface($plugin);

        if ($context === null) {
            $fallback = $this->fallback();

            if ($fallback !== null) {
                return $fallback->authorizeRelationManager($relationManager, $action, $record, $plugin, $otherwise);
            }
        }

        $resource = FilamentContext::relationResource($relationManager);

        if ($resource !== null) {
            return $this->authorizeResource($resource, $action, $record, $plugin);
        }

        $enforced = $context !== null ? $context->enforced() : $plugin->isEnforced();

        return $enforced ? FilamentContext::refused('azguard.filament.resource') : ($otherwise ?? Response::allow(...))();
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
        $otherwise ??= Response::allow(...);
        $context = FilamentContext::forAzGuardSurface($plugin);

        if ($context !== null) {
            return $context->authorizePage($page, $otherwise);
        }

        $fallback = $this->fallback();

        return $fallback !== null
            ? $fallback->authorizePage($page, $plugin, $otherwise)
            : $otherwise();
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
        $otherwise ??= Response::allow(...);
        $context = FilamentContext::forAzGuardSurface($plugin);

        if ($context !== null) {
            return $context->authorizeWidget($widget, $otherwise);
        }

        $fallback = $this->fallback();

        return $fallback !== null
            ? $fallback->authorizeWidget($widget, $plugin, $otherwise)
            : $otherwise();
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
        $context = FilamentContext::forAzGuardSurface($plugin);

        if ($context !== null) {
            return $context->scopeVisibleQuery($resource, $query);
        }

        $fallback = $this->fallback();

        return $fallback !== null
            ? $fallback->scopeVisibleQuery($resource, $query, $plugin)
            : $query;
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
        $context = FilamentContext::forAzGuardSurface($plugin, serving: true);

        if ($context !== null) {
            return $context->before($user, $ability, $arguments);
        }

        $fallback = $this->fallback();

        return $fallback !== null
            ? $fallback->beforeGate($user, $ability, $arguments, $plugin)
            : FilamentContext::beforeForPlugin($plugin, $user, $ability, $arguments);
    }

    /**
     * @param  class-string  $relationManager
     */
    public function resolveRelationAbility(
        string $relationManager,
        FilamentPanelPlugin $plugin,
    ): ?string {
        return FilamentContext::declaredRelationAbility($relationManager);
    }

    public function canExport(FilamentPanelPlugin $plugin): bool
    {
        $context = FilamentContext::forAzGuardSurface($plugin, serving: true) ?? FilamentContext::forAzGuardSurface($plugin);

        if ($context !== null) {
            if (! $context->enforced()) {
                return true;
            }

            try {
                return AzGuard::panel($context->guardPanel())->definition()->settings()->reads() === Reads::Primary;
            } catch (Throwable) {
                return false;
            }
        }

        if ($plugin instanceof AzGuardPlugin) {
            if (! $plugin->isEnforced()) {
                return true;
            }

            try {
                $guardPanel = $plugin->getGuardPanel();
            } catch (InvalidConfigurationException) {
                return false;
            }

            try {
                return AzGuard::panel($guardPanel)->definition()->settings()->reads() === Reads::Primary;
            } catch (Throwable) {
                return false;
            }
        }

        $fallback = $this->fallback();

        return $fallback !== null ? $fallback->canExport($plugin) : true;
    }

    private function fallback(): ?FilamentSurfaceGate
    {
        $container = app();

        if (! $container->bound(AzGuardFilamentConfigurationRegistrar::FALLBACK_GATE)) {
            return null;
        }

        $gate = $container->make(AzGuardFilamentConfigurationRegistrar::FALLBACK_GATE);

        return $gate instanceof FilamentSurfaceGate && ! $gate instanceof self ? $gate : null;
    }
}
