<?php

declare(strict_types=1);

namespace Packman\Filament\Internal\Surface;

use BackedEnum;
use Closure;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource as FilamentResource;
use Filament\Widgets\Widget;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Str;
use Override;
use Packman\Attributes\Internal;
use Packman\Context\Contracts\ContextResolverInterface;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Context\Data\ScopeRef;
use Packman\Context\Exceptions\ScopeUnavailableException;
use Packman\Filament\Contracts\FilamentPanelPlugin;
use Packman\Filament\Contracts\WritePdoRefreshingSurfaceGate;
use Packman\Filament\Enums\FilamentErrorCode;
use Packman\Filament\Internal\Reflection\ClassTraits;
use Packman\Panels\Contracts\Admission\PanelAdmitter;
use Packman\Panels\Contracts\Registry\PanelRegistry;
use Packman\Panels\Enums\Admission\TenantMode;
use Packman\Panels\Enums\Panel\Reads;
use Throwable;
use UnitEnum;

use function Filament\get_authorization_response;

/**
 * Default Filament surface authorization gate backed by Laravel Gate/Policies and optional PanelRegistry/Admitter.
 */
#[Internal]
final readonly class DefaultFilamentSurfaceGate implements WritePdoRefreshingSurfaceGate
{
    public function __construct(
        private Gate $gate,
        private ?PanelRegistry $panels = null,
        private ?PanelAdmitter $admission = null,
        private ?ContextResolverInterface $context = null,
        private ?Container $container = null,
    ) {}

    /**
     * @param  class-string<FilamentResource>  $resource
     */
    #[Override]
    public function authorizeResource(
        string $resource,
        string|UnitEnum $action,
        ?Model $record,
        FilamentPanelPlugin $plugin,
    ): Response {
        $context = FilamentContext::current();

        if ($context === null || $context->excludes('resources', $resource)) {
            return $this->fallbackResponse($resource, $action, $record, enforced: false);
        }

        $ability = FilamentContext::ability($action);
        $user = null;

        if ($plugin->isEnforced()) {
            $user = Filament::auth()->user();

            if ($user === null) {
                return self::refused(FilamentErrorCode::AuthorizationDenied);
            }

            if (! $this->guardPanelAllows($plugin, $ability, $user)) {
                return self::refused(FilamentErrorCode::AuthorizationDenied);
            }

            if ($record !== null) {
                $record = $this->freshRecord($resource, $record, $ability);

                if (! $record instanceof Model) {
                    return self::refused(FilamentErrorCode::AuthorizationDenied);
                }
            }
        }

        $key = $context->resourceKey($resource, $action);

        if ($this->gate->has($key)) {
            $user ??= Filament::auth()->user();

            if ($user === null) {
                return self::refused(FilamentErrorCode::AuthorizationDenied);
            }

            return $this->gate->forUser($user)->inspect($key, $record !== null ? [$record] : []);
        }

        return $this->fallbackResponse($resource, $action, $record, enforced: $plugin->isEnforced(), user: $user);
    }

    public function checkGuardPanel(FilamentPanelPlugin $plugin, string $ability, object $user): bool
    {
        return $this->guardPanelAllows($plugin, $ability, $user);
    }

    /**
     * Authorizes a record freshly read from the write PDO after panel-level admission has already been verified.
     *
     * @param  class-string<FilamentResource>  $resource
     */
    public function authorizeFreshRecord(
        string $resource,
        string|UnitEnum $action,
        Model $record,
        FilamentContext $context,
        object $user,
    ): Response {
        if (! is_a($record, $resource::getModel(), true) || $record->getKey() === null) {
            return self::refused(FilamentErrorCode::AuthorizationDenied);
        }

        $key = $context->resourceKey($resource, $action);

        if ($this->gate->has($key)) {
            return $this->gate->forUser($user)->inspect($key, [$record]);
        }

        return $this->fallbackResponse($resource, $action, $record, enforced: $context->plugin->isEnforced(), user: $user);
    }

    /**
     * @param  class-string<RelationManager>  $relationManager
     * @param  (Closure(): Response)|null  $otherwise
     */
    #[Override]
    public function authorizeRelationManager(
        string $relationManager,
        string|UnitEnum $action,
        ?Model $record,
        FilamentPanelPlugin $plugin,
        ?Closure $otherwise = null,
    ): Response {
        $resource = FilamentContext::relationResource($relationManager);

        if ($resource !== null) {
            return $this->authorizeResource($resource, $action, $record, $plugin);
        }

        if ($plugin->isEnforced()) {
            return self::refused(FilamentErrorCode::AuthorizationDenied);
        }

        return ($otherwise ?? Response::allow(...))();
    }

    /**
     * @param  class-string<Page>  $page
     * @param  (Closure(): Response)|null  $otherwise
     */
    #[Override]
    public function authorizePage(
        string $page,
        FilamentPanelPlugin $plugin,
        ?Closure $otherwise = null,
    ): Response {
        return $this->authorizeSimpleSurface(
            group: 'pages',
            surface: $page,
            keyResolver: static fn (FilamentContext $context): string => $context->pageKey($page),
            plugin: $plugin,
            otherwise: $otherwise,
        );
    }

    /**
     * @param  class-string<Widget>  $widget
     * @param  (Closure(): Response)|null  $otherwise
     */
    #[Override]
    public function authorizeWidget(
        string $widget,
        FilamentPanelPlugin $plugin,
        ?Closure $otherwise = null,
    ): Response {
        return $this->authorizeSimpleSurface(
            group: 'widgets',
            surface: $widget,
            keyResolver: static fn (FilamentContext $context): string => $context->widgetKey($widget),
            plugin: $plugin,
            otherwise: $otherwise,
        );
    }

    /**
     * @param  'pages'|'widgets'  $group
     * @param  Closure(FilamentContext): string  $keyResolver
     * @param  (Closure(): Response)|null  $otherwise
     */
    private function authorizeSimpleSurface(
        string $group,
        string $surface,
        Closure $keyResolver,
        FilamentPanelPlugin $plugin,
        ?Closure $otherwise,
    ): Response {
        $fallback = $otherwise ?? Response::allow(...);
        $context = FilamentContext::current();

        if ($context === null || $context->excludes($group, $surface)) {
            return $fallback();
        }

        $user = Filament::auth()->user();

        if ($plugin->isEnforced() && ($user === null || ! $this->guardPanelAllows($plugin, 'view', $user))) {
            return self::refused(FilamentErrorCode::AuthorizationDenied);
        }

        $key = $keyResolver($context);

        if ($this->gate->has($key)) {
            return $user === null
                ? self::refused(FilamentErrorCode::AuthorizationDenied)
                : $this->gate->forUser($user)->inspect($key);
        }

        return $plugin->isEnforced() ? self::refused(FilamentErrorCode::AuthorizationDenied) : $fallback();
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<FilamentResource>  $resource
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    #[Override]
    public function scopeVisibleQuery(
        string $resource,
        Builder $query,
        FilamentPanelPlugin $plugin,
    ): Builder {
        $context = FilamentContext::current();

        if ($context === null || ! $plugin->isEnforced() || $context->excludes('resources', $resource)) {
            return $query;
        }

        $user = Filament::auth()->user();

        if ($user === null || ! $this->guardPanelAllows($plugin, 'view', $user)) {
            return $query->whereKey([]);
        }

        $viewAnyKey = $context->resourceKey($resource, 'view_any');

        if (isset(PluginLookupCache::abilitySet($plugin)['view_any'])) {
            $allowed = $this->gate->has($viewAnyKey)
                ? $this->gate->forUser($user)->allows($viewAnyKey)
                : $this->authorizeResource($resource, 'view_any', null, $plugin)->allowed();

            if (! $allowed) {
                return $query->whereKey([]);
            }
        }

        $viewKey = $context->resourceKey($resource, 'view');

        if ($this->gate->has($viewKey) && $this->gate->forUser($user)->denies($viewKey)) {
            return $query->whereKey([]);
        }

        return $query;
    }

    /**
     * @param  array<mixed>  $arguments
     */
    #[Override]
    public function beforeGate(
        ?object $user,
        string $ability,
        array $arguments,
        FilamentPanelPlugin $plugin,
    ): ?bool {
        if (! $plugin->isEnforced() || ! isset(PluginLookupCache::abilitySet($plugin)[FilamentContext::ability($ability)])) {
            return null;
        }

        $model = $arguments[0] ?? null;
        $model = match (true) {
            $model instanceof Model => $model::class,
            is_string($model) && is_subclass_of($model, Model::class) => $model,
            default => null,
        };

        if ($model === null || $this->gate->has($ability)) {
            return null;
        }

        $policy = $this->gate->getPolicyFor($model);

        if (! is_object($policy)) {
            return false;
        }

        return self::resolvePolicyMethod($policy, $ability) !== null ? null : false;
    }

    /**
     * @param  class-string  $relationManager
     */
    #[Override]
    public function resolveRelationAbility(
        string $relationManager,
        FilamentPanelPlugin $plugin,
    ): ?string {
        return null;
    }

    #[Override]
    public function canExport(FilamentPanelPlugin $plugin): bool
    {
        $guardPanelId = $plugin->getGuardPanel();

        if ($guardPanelId === null) {
            return true;
        }

        if ($this->panels === null) {
            return false;
        }

        try {
            $panel = $this->panels->find($guardPanelId);
        } catch (Throwable) {
            return false;
        }

        return $panel !== null && $panel->settings()->reads() === Reads::Primary;
    }

    private function guardPanelAllows(FilamentPanelPlugin $plugin, string $ability, object $user): bool
    {
        $guardPanelId = $plugin->getGuardPanel();

        if ($guardPanelId === null) {
            return true;
        }

        if ($this->panels === null) {
            return false;
        }

        try {
            $panel = $this->panels->find($guardPanelId);
        } catch (Throwable) {
            return false;
        }

        if ($panel === null) {
            return false;
        }

        if (! in_array($ability, ['view', 'view_any'], true) && $panel->settings()->reads() !== Reads::Primary) {
            return false;
        }

        $requiresAdmission = $panel->subjectModels() !== [] || $panel->tenantMode() === TenantMode::Required;
        $entryPermission = $panel->entry();

        if ($entryPermission !== null) {
            $key = self::actionName($entryPermission);

            if (! $this->gate->has($key) || $this->gate->forUser($user)->denies($key)) {
                return false;
            }
        }

        if ($this->admission === null) {
            return ! $requiresAdmission;
        }

        $scope = $this->resolveScope();

        if ($scope === null) {
            return false;
        }
        $id = $scope->id();

        if (! self::acceptsTenant($panel->tenantMode(), $id)) {
            return false;
        }

        $snapshot = $scope instanceof ScopeRef ? $scope : new ScopeRef($id);

        try {
            $admitted = $this->admission->admit($panel, $user, $snapshot);
        } catch (ScopeUnavailableException) {
            return false;
        }

        return $admitted !== null
            && ! $admitted->scopedWitness
            && $admitted->scopeType === null
            && $admitted->scopeId === null
            && $admitted->tenant->id() === $id
            && $scope->id() === $id
            && $this->resolveScope()?->id() === $id;
    }

    private static function acceptsTenant(TenantMode $mode, string $id): bool
    {
        // Filament also supports installed packman-panels 0.1.x releases predating accepts().
        if (method_exists($mode, 'accepts')) {
            return $mode->accepts($id);
        }

        $normalized = strtolower(trim($id));

        return $normalized !== '' && ($mode === TenantMode::None || ! in_array($normalized, ['global', 'system'], true));
    }

    private function resolveScope(): ?ContextScopeInterface
    {
        $resolver = $this->context;

        if ($resolver === null && $this->container !== null && $this->container->bound(ContextResolverInterface::class)) {
            $resolver = $this->container->make(ContextResolverInterface::class);
        }

        if ($resolver === null) {
            return new ScopeRef('global');
        }

        try {
            return $resolver->current();
        } catch (ScopeUnavailableException) {
            return null;
        }
    }

    /**
     * @param  class-string<FilamentResource>  $resource
     */
    private function fallbackResponse(
        string $resource,
        string|UnitEnum $action,
        ?Model $record,
        bool $enforced,
        ?object $user = null,
    ): Response {
        if (! $enforced && $resource::shouldSkipAuthorization()) {
            return Response::allow();
        }

        $target = $record ?? $resource::getModel();
        $actionName = self::actionName($action);
        $policy = $this->gate->getPolicyFor($target);
        $policyMethod = is_object($policy) ? self::resolvePolicyMethod($policy, $actionName) : null;

        if (! $enforced) {
            return get_authorization_response($policyMethod ?? $action, $target, $resource::shouldCheckPolicyExistence());
        }

        $user ??= Filament::auth()->user();

        if ($user === null) {
            return self::refused(FilamentErrorCode::AuthorizationDenied);
        }

        if ($policyMethod !== null) {
            return $this->gate->forUser($user)->inspect($policyMethod, [$target]);
        }

        if (! $resource::shouldCheckPolicyExistence()) {
            $ability = $this->resolveGateAbility($actionName);

            if ($ability !== null) {
                return $this->gate->forUser($user)->inspect($ability, [$target]);
            }
        }

        return self::refused(FilamentErrorCode::AuthorizationDenied);
    }

    private function resolveGateAbility(string $actionName): ?string
    {
        return self::resolveCamelMatch($actionName, $this->gate->has(...));
    }

    private static function actionName(string|UnitEnum $action): string
    {
        return match (true) {
            $action instanceof BackedEnum => (string) $action->value,
            $action instanceof UnitEnum => $action->name,
            default => $action,
        };
    }

    private static function resolvePolicyMethod(object $policy, string $actionName): ?string
    {
        return self::resolveCamelMatch($actionName, static fn (string $candidate): bool => method_exists($policy, $candidate));
    }

    /** @param callable(string): bool $matcher */
    private static function resolveCamelMatch(string $name, callable $matcher): ?string
    {
        if ($matcher($name)) {
            return $name;
        }

        if (str_contains($name, '_') || str_contains($name, '-')) {
            $camel = Str::camel($name);

            if ($matcher($camel)) {
                return $camel;
            }
        }

        return null;
    }

    /**
     * @param  class-string<FilamentResource>  $resource
     */
    private function freshRecord(string $resource, Model $record, string $ability): ?Model
    {
        try {
            if (! is_a($record, $resource::getModel(), true) || $record->getKey() === null) {
                return null;
            }

            $query = $record->newQuery();
            $query->getQuery()->useWritePdo();

            if (ClassTraits::has($record, SoftDeletes::class) && in_array($ability, ['restore', 'force_delete'], true)) {
                $query->withoutGlobalScope(SoftDeletingScope::class);
            }

            return $query->whereKey($record->getKey())->first();
        } catch (Throwable) {
            return null;
        }
    }

    private static function refused(FilamentErrorCode $code): Response
    {
        return Response::deny(code: $code->value())->withStatus(403);
    }
}
