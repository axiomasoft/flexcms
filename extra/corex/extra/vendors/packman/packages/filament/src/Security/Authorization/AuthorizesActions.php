<?php

declare(strict_types=1);

namespace Packman\Filament\Security\Authorization;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\AssociateAction;
use Filament\Actions\AttachAction;
use Filament\Actions\BulkAction;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\DetachAction;
use Filament\Actions\DetachBulkAction;
use Filament\Actions\DissociateAction;
use Filament\Actions\DissociateBulkAction;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Actions\ExportAction;
use Filament\Actions\ExportBulkAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\ReplicateAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource as FilamentResource;
use Filament\Tables\Contracts\HasTable;
use Filament\Widgets\TableWidget;
use Filament\Widgets\Widget;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Livewire\ImplicitlyBoundMethod;
use Packman\Attributes\Internal;
use Packman\Filament\Contracts\FilamentSurfaceGate;
use Packman\Filament\Contracts\WritePdoRefreshingSurfaceGate;
use Packman\Filament\Internal\Configuration\FilamentOptions;
use Packman\Filament\Internal\Reflection\ClassTraits;
use Packman\Filament\Internal\Surface\DefaultFilamentSurfaceGate;
use Packman\Filament\Internal\Surface\FilamentContext;
use Packman\Filament\PackmanFilamentPlugin;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionProperty;
use Throwable;

/**
 * Default authorization for Filament actions and fresh write-PDO verification for bulk selections.
 */
#[Internal]
final class AuthorizesActions
{
    /** @var list<string> */
    private const array EARLY_BULK_HOOKS = ['beforeFormFilled', 'afterFormFilled', 'beforeFormValidated', 'afterFormValidated', 'mountUsing'];

    /** @var array<class-string, array<string, ?ReflectionProperty>> */
    private static array $reflectionProperties = [];

    public static function configure(Action $action): void
    {
        $action->authorize(static function (Action $action): Response {
            $livewire = $action->getHasActionsLivewire();
            $otherwise = $livewire?->getDefaultActionAuthorizationResponse($action);
            $context = FilamentContext::serving();
            $resource = FilamentContext::resourceOf($livewire);

            if ($context?->enforced() !== true || ($resource !== null && $context->excludes('resources', $resource))) {
                return $otherwise ?? Response::allow();
            }

            if ($resource === null) {
                if ($livewire instanceof Widget && $context->excludes('widgets', $livewire::class)) {
                    return $otherwise ?? Response::allow();
                }

                // A resource-less component is a Page (boot-gated by RefusesSurfaceBoot), a SimplePage such as login
                // (public by design), or a page of a resource that another plugin registers without AuthorizesResource
                // (gated by that resource's canX()). Only a widget table has no gate of its own, so only a widget
                // falls back to deny.
                return $otherwise ?? ($livewire instanceof Widget ? Response::deny() : Response::allow());
            }

            if (self::changesRelation($action) || (self::writesOwnerRow($action) && FilamentContext::ownerOf($livewire) !== null)) {
                $owner = self::relation($action, $livewire, $resource);

                if (! $owner->allowed()) {
                    return $owner;
                }

                return ($otherwise !== null && ! $otherwise->allowed()) ? $otherwise : ($otherwise ?? $owner);
            }

            $record = $action->getRecord();
            $ability = self::ability($action);
            $bulkQuery = $action instanceof BulkAction && $livewire instanceof HasTable && $livewire->getTable()->hasQuery();

            $decision = FilamentGate::resource(
                $resource,
                $bulkQuery && ! str_ends_with($ability, '_any') ? $ability.'_any' : $ability,
                $record instanceof Model && ! self::exports($action) ? $record : null,
            );

            if (! $decision->allowed()) {
                return $decision;
            }

            return ($otherwise !== null && ! $otherwise->allowed()) ? $otherwise : $decision;
        });

        if (! $action instanceof BulkAction) {
            return;
        }

        $action->authorizeIndividualRecords(static function (Model $record) use ($action): Response {
            $livewire = $action->getLivewire();
            $context = FilamentContext::serving();
            $resource = FilamentContext::resourceOf($livewire);

            if ($context?->enforced() !== true || ($resource !== null && $context->excludes('resources', $resource))) {
                $filament = $livewire instanceof HasActions ? $livewire->getDefaultActionIndividualRecordAuthorizationResponseResolver($action) : null;
                $response = $filament === null ? null : $filament($record);

                return $response instanceof Response ? $response : Response::allow();
            }

            if ($resource !== null && self::changesRelation($action)) {
                return self::relation($action, $livewire, $resource);
            }

            if ($resource === null && $livewire instanceof Widget && $context->excludes('widgets', $livewire::class)) {
                return Response::allow();
            }

            return $resource === null
                ? Response::deny()
                : FilamentGate::resource($resource, self::exports($action) ? 'view' : self::ability($action), $record);
        });
    }

    public function __invoke(object $action): void
    {
        if (! $action instanceof Action) {
            return;
        }

        $context = FilamentContext::serving();

        if ($context?->enforced() !== true) {
            return;
        }

        $livewire = $action->getLivewire();
        $resource = FilamentContext::resourceOf($livewire);

        if ($resource !== null) {
            if ($context->excludes('resources', $resource)) {
                return;
            }
        } elseif (! $livewire instanceof Widget || $context->excludes('widgets', $livewire::class)) {
            return;
        }

        abort_unless($action->getAuthorizationResponse()->allowed(), 403);

        if (! $action instanceof BulkAction) {
            return;
        }

        if (! $livewire instanceof HasTable || ! $livewire instanceof HasActions || ! $livewire->getTable()->hasQuery()) {
            return;
        }

        abort_unless($action->shouldAuthorizeIndividualRecords(), 403);

        if ($action instanceof ExportBulkAction) {
            $action->fetchSelectedRecords();
        }

        if ($livewire->getDefaultActionIndividualRecordAuthorizationResponseResolver($action) !== null
            && self::usesFilteredBulkSelection($action)) {
            $action->fetchSelectedRecords();

            return;
        }

        $tracking = self::readProperty($livewire, 'isTrackingDeselectedTableRecords') === true;

        $selected = self::keys(self::readProperty($livewire, 'selectedTableRecords'));

        self::keys(self::readProperty($livewire, 'deselectedTableRecords'));

        abort_if($tracking && $selected !== [], 403);

        $resolved = [];
        $selectionQuery = $livewire->getSelectedTableRecordsQuery();
        $selectionQuery->getQuery()->useWritePdo();

        $surfaceGate = self::surfaceGate();

        if (
            $surfaceGate instanceof DefaultFilamentSurfaceGate
            && $resource !== null
            && ! self::changesRelation($action)
            && self::usesDefaultIndividualAuthorization($action)
        ) {
            $ability = self::bulkIndividualAbility($action);
            $user = Filament::auth()->user();

            abort_unless($user !== null && $surfaceGate->checkGuardPanel($context->plugin, $ability, $user), 403);

            $selectionQuery->chunk(100, static function ($records) use ($livewire, $resource, $ability, $context, $user, $surfaceGate, &$resolved): void {
                if ($records->isEmpty()) {
                    return;
                }

                $first = $records->first();

                /** @var list<int|string> $keys */
                $keys = [];
                /** @var list<string> $chunkTableKeys */
                $chunkTableKeys = [];

                foreach ($records as $record) {
                    $key = $record->getKey();
                    abort_unless(is_a($record, $resource::getModel(), true) && (is_int($key) || is_string($key)), 403);

                    $keys[] = $key;
                    $chunkTableKeys[] = $livewire->getTableRecordKey($record);
                }

                $freshQuery = $first->newQuery();
                $freshQuery->getQuery()->useWritePdo();

                if (ClassTraits::has($first, SoftDeletes::class) && in_array($ability, ['restore', 'force_delete'], true)) {
                    $freshQuery->withoutGlobalScope(SoftDeletingScope::class);
                }

                /** @var array<int|string, Model> $freshByKey */
                $freshByKey = [];

                foreach ($freshQuery->whereKey(array_values(array_unique($keys)))->get() as $freshRecord) {
                    $freshKey = $freshRecord->getKey();

                    if (is_int($freshKey) || is_string($freshKey)) {
                        $freshByKey[$freshKey] = $freshRecord;
                    }
                }

                foreach ($keys as $index => $key) {
                    $freshRecord = $freshByKey[$key] ?? null;

                    abort_unless(
                        $freshRecord instanceof Model
                        && $surfaceGate->authorizeFreshRecord($resource, $ability, $freshRecord, $context, $user)->allowed(),
                        403,
                    );

                    $resolved[] = $chunkTableKeys[$index];
                }
            });
        } else {
            $selectionQuery->each(function (Model $record) use ($action, $livewire, &$resolved): void {
                abort_unless($action->getIndividualRecordAuthorizationResponse($record)->allowed(), 403);
                $resolved[] = $livewire->getTableRecordKey($record);
            }, 100);
        }

        if (! $tracking) {
            abort_unless(array_diff($selected, $resolved) === [], 403);
        }
    }

    /**
     * Checks early bulk lifecycle hooks before ActionCalling fires while the explicit selection is intact.
     *
     * @param  array<mixed>  $params
     */
    public static function beforeCall(object $component, string $method, array $params): void
    {
        $isWidgetTable = $component instanceof Widget && $component instanceof HasTable && $component instanceof HasActions;

        if (! in_array($method, ['mountAction', 'callMountedAction'], true)
            || (! $component instanceof ResourcePage && ! $component instanceof RelationManager && ! $isWidgetTable)) {
            return;
        }

        $context = FilamentContext::serving();

        if ($context?->enforced() !== true) {
            return;
        }

        if ($isWidgetTable) {
            if ($context->excludes('widgets', $component::class)) {
                return;
            }
        } else {
            $resource = FilamentContext::resourceOf($component);

            if ($resource === null || $context->excludes('resources', $resource)) {
                return;
            }
        }

        if ($method === 'mountAction') {
            try {
                $resolved = ImplicitlyBoundMethod::resolveMethodDependencies(app(), [$component, $method], $params);
            } catch (Throwable) {
                abort(403);
            }

            $bound = is_array($resolved) && is_array($resolved['named'] ?? null) ? $resolved['named'] : [];
            $name = $bound['name'] ?? null;
            $arguments = $bound['arguments'] ?? [];
            $actionContext = $bound['context'] ?? [];
            abort_unless(is_string($name) && is_array($arguments) && is_array($actionContext), 403);

            $mounted = property_exists($component, 'mountedActions') ? $component->mountedActions : [];
            /** @var list<array<string, mixed>|string> $actionStack */
            $actionStack = [];

            if (is_array($mounted)) {
                foreach ($mounted as $entry) {
                    if (is_string($entry)) {
                        $actionStack[] = $entry;
                    } elseif (is_array($entry)) {
                        $normalized = [];

                        foreach ($entry as $k => $v) {
                            $normalized[(string) $k] = $v;
                        }

                        $actionStack[] = $normalized;
                    }
                }
            }

            $actionStack[] = ['name' => $name, 'arguments' => $arguments, 'context' => $actionContext];

            try {
                if ($component instanceof ResourcePage || $component instanceof RelationManager || $component instanceof TableWidget) {
                    $action = $component->getAction($actionStack, isMounting: false);
                } else {
                    $action = new ReflectionMethod($component, 'getAction')->invoke($component, $actionStack, false);
                }
            } catch (ActionNotResolvableException) {
                return;
            }
        } else {
            $action = method_exists($component, 'getMountedAction') ? $component->getMountedAction() : null;
        }

        if ($action instanceof BulkAction && self::hasHooks($action, self::EARLY_BULK_HOOKS)) {
            (new self)($action);
        }
    }

    /**
     * @return list<string>
     */
    private static function keys(mixed $keys): array
    {
        abort_unless(is_array($keys), 403);

        $validated = [];

        foreach ($keys as $key) {
            abort_unless(is_string($key) || is_int($key), 403);
            $validated[] = (string) $key;
        }

        return array_values(array_unique($validated));
    }

    private static function usesFilteredBulkSelection(BulkAction $action): bool
    {
        $callback = $action->getActionFunction();

        if (! $callback instanceof Closure) {
            return false;
        }

        $scope = new ReflectionFunction($callback)->getClosureScopeClass()?->getName();

        if (! in_array($scope, [
            DeleteBulkAction::class,
            ForceDeleteBulkAction::class,
            RestoreBulkAction::class,
        ], true)) {
            return false;
        }

        return ! self::hasHooks($action, ['using', 'before', 'after', ...self::EARLY_BULK_HOOKS]);
    }

    /**
     * @param  list<string>  $hooks
     */
    private static function hasHooks(Action $action, array $hooks): bool
    {
        return array_any($hooks, static fn (string $hook): bool => self::readProperty($action, $hook) !== null);
    }

    private static function usesDefaultIndividualAuthorization(BulkAction $action): bool
    {
        $resolver = self::readProperty($action, 'authorizeIndividualRecords');

        if (! $resolver instanceof Closure) {
            return false;
        }

        $scope = new ReflectionFunction($resolver)->getClosureScopeClass()?->getName();

        return $scope === self::class || $scope === PackmanFilamentPlugin::class;
    }

    private static function bulkIndividualAbility(BulkAction $action): string
    {
        return match (true) {
            $action instanceof DeleteBulkAction => 'delete',
            $action instanceof ForceDeleteBulkAction => 'force_delete',
            $action instanceof RestoreBulkAction => 'restore',
            self::exports($action) => 'view',
            default => self::ability($action),
        };
    }

    private static function readProperty(object $target, string $property): mixed
    {
        $class = $target::class;

        if (! array_key_exists($property, self::$reflectionProperties[$class] ?? [])) {
            self::$reflectionProperties[$class][$property] = property_exists($target, $property)
                ? new ReflectionProperty($target, $property)
                : null;
        }

        $reflection = self::$reflectionProperties[$class][$property];

        return $reflection?->getValue($target);
    }

    private static function writesOwnerRow(Action $action): bool
    {
        return $action instanceof CreateAction || $action instanceof ReplicateAction;
    }

    private static function changesRelation(Action $action): bool
    {
        return $action instanceof AttachAction
            || $action instanceof AssociateAction
            || $action instanceof DetachAction
            || $action instanceof DetachBulkAction
            || $action instanceof DissociateAction
            || $action instanceof DissociateBulkAction;
    }

    /**
     * @param  class-string<FilamentResource>  $related
     */
    private static function relation(Action $action, mixed $livewire, string $related): Response
    {
        $owner = FilamentContext::ownerOf($livewire);

        if ($owner === null || ! is_object($livewire)) {
            return Response::deny();
        }

        $ownerRecord = $owner[1];

        if ($ownerRecord::class !== $owner[0]::getModel() || $ownerRecord->getKey() === null) {
            return Response::deny();
        }

        $context = FilamentContext::current();
        $surfaceGate = self::surfaceGate();

        if (! ($surfaceGate instanceof WritePdoRefreshingSurfaceGate && $context !== null && $context->enforced() && ! $context->excludes('resources', $owner[0]))) {
            $ownerQuery = $ownerRecord->newQuery();
            $ownerQuery->getQuery()->useWritePdo();
            $fresh = $ownerQuery->whereKey($ownerRecord->getKey())->first();

            if (! $fresh instanceof Model || $fresh::class !== $owner[0]::getModel()) {
                return Response::deny();
            }

            $ownerRecord = $fresh;
        }

        $response = FilamentGate::resource($owner[0], FilamentGate::relationAbility($livewire::class), $ownerRecord);

        if (! $response->allowed() || (! $action instanceof AttachAction && ! $action instanceof AssociateAction)) {
            return $response;
        }

        return FilamentGate::resource($related, 'view_any');
    }

    private static function ability(Action $action): string
    {
        if (self::exports($action)) {
            return 'view_any';
        }

        $name = FilamentContext::ability($action->getName() ?? 'unnamed');
        $aliases = self::abilityAliases();

        return $aliases[$name] ?? $name;
    }

    /** @return array<string, string> */
    private static function abilityAliases(): array
    {
        $plugin = FilamentContext::serving()?->plugin;

        if ($plugin instanceof PackmanFilamentPlugin) {
            return $plugin->getAbilityAliases();
        }

        if (app()->bound(FilamentOptions::class)) {
            return resolve(FilamentOptions::class)->abilityAliases;
        }

        return FilamentOptions::DEFAULT_ABILITY_ALIASES;
    }

    private static function surfaceGate(): FilamentSurfaceGate
    {
        return resolve(FilamentSurfaceGate::class);
    }

    private static function exports(Action $action): bool
    {
        return $action instanceof ExportAction || $action instanceof ExportBulkAction;
    }
}
