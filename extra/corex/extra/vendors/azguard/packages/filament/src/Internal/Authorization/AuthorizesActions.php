<?php

declare(strict_types=1);

namespace AzGuard\Filament\Internal\Authorization;

use AzGuard\Filament\Authorization\FilamentGate;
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
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource as FilamentResource;
use Filament\Support\Components\ComponentManager;
use Filament\Support\Components\Contracts\ScopedComponentManager;
use Filament\Tables\Contracts\HasTable;
use Filament\Widgets\Widget;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\ImplicitlyBoundMethod;
use Packman\Attributes\Internal;
use ReflectionFunction;
use ReflectionProperty;
use Throwable;
use WeakMap;

/**
 * Default checks for custom actions, and a fresh check before a bulk callback can consume selected records or keys.
 *
 * @internal
 */
#[Internal]
final class AuthorizesActions
{
    private const array EARLY_BULK_HOOKS = ['beforeFormFilled', 'afterFormFilled', 'beforeFormValidated', 'afterFormValidated', 'mountUsing'];

    public static function configure(Action $action): void
    {
        // An action may be constructed before the request selects its panel. Decide at execution, not instantiation.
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

                // A widget table has no resource. An empty default response must not allow a row action.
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

            $decision = FilamentGate::resource($resource, $bulkQuery && ! str_ends_with($ability, '_any') ? $ability.'_any' : $ability,
                $record instanceof Model && ! self::exports($action) ? $record : null);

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
                return self::defaultIndividualRecordResponse($action, $livewire, $record) ?? Response::allow();
            }

            if ($resource !== null && self::changesRelation($action)) {
                return self::relation($action, $livewire, $resource);
            }

            if (self::allowsUnresolvedRecord($context, $resource, $livewire)) {
                return Response::allow();
            }

            return $resource === null ? Response::deny() : FilamentGate::resource($resource, self::exports($action) ? 'view' : self::ability($action), $record);
        });
    }

    /**
     * Inside a Filament panel with the plugin, a bulk action that deletes, force-deletes or restores decides every
     * selected record, and the records offered to attach or associate are the ones the user may view.
     */
    public static function authorizeRecordsOfActions(): void
    {
        /** @var WeakMap<ScopedComponentManager, true>|null $configured */
        static $configured = null;
        $configured ??= new WeakMap;
        $manager = ComponentManager::resolve();

        if (isset($configured[$manager])) {
            return;
        }
        $configured[$manager] = true;

        BulkAction::configureUsing(static function (BulkAction $action): void {
            $ability = match (true) {
                $action instanceof DeleteBulkAction => 'delete',
                $action instanceof ForceDeleteBulkAction => 'force_delete',
                $action instanceof RestoreBulkAction => 'restore',
                default => null,
            };

            if ($ability === null) {
                return;
            }
            $action->fetchSelectedRecords()->authorizeIndividualRecords(static function (Model $record) use ($action, $ability): Response {
                $context = FilamentContext::serving();
                $livewire = $action->getLivewire();
                $resource = $context === null ? null : FilamentContext::resourceOf($livewire);

                if ($context !== null && $resource !== null && ! $context->excludes('resources', $resource)) {
                    return FilamentGate::resource($resource, $ability, $record);
                }

                $response = self::defaultIndividualRecordResponse($action, $livewire, $record);

                if ($response !== null) {
                    return $response;
                }

                return self::allowsUnresolvedRecord($context, $resource, $livewire) ? Response::allow() : Response::deny();
            });
        });

        $visible = static function (AttachAction|AssociateAction $action): void {
            $action->recordSelectOptionsQuery(static function (Builder $query) use ($action): Builder {
                $context = FilamentContext::serving();
                $resource = FilamentContext::resourceOf($action->getLivewire());

                return $context?->enforced() !== true || $resource === null || $context->excludes('resources', $resource)
                    ? $query
                    : FilamentGate::visible($resource, $query);
            });
        };
        AttachAction::configureUsing($visible);
        AssociateAction::configureUsing($visible);
    }

    private static function defaultIndividualRecordResponse(BulkAction $action, mixed $livewire, Model $record): ?Response
    {
        $filament = $livewire instanceof HasActions ? $livewire->getDefaultActionIndividualRecordAuthorizationResponseResolver($action) : null;
        $response = $filament === null ? null : $filament($record);

        return $response instanceof Response ? $response : null;
    }

    /** @param class-string<FilamentResource>|null $resource */
    private static function allowsUnresolvedRecord(?FilamentContext $context, ?string $resource, mixed $livewire): bool
    {
        return $context?->enforced() !== true
            || ($resource !== null && $context->excludes('resources', $resource))
            || ($resource === null && $livewire instanceof Widget && $context->excludes('widgets', $livewire::class));
    }

    public function __invoke(object $action): void
    {
        if (! $action instanceof Action) {
            return;
        }
        $context = FilamentContext::serving();
        $resource = FilamentContext::resourceOf($action->getLivewire());

        if ($context?->enforced() !== true || $resource === null || $context->excludes('resources', $resource)) {
            return;
        }
        abort_unless($action->getAuthorizationResponse()->allowed(), 403);

        if (! $action instanceof BulkAction) {
            return;
        }
        $livewire = $action->getLivewire();

        // Grant editors use array records and do their atomic target/fingerprint checks in the core writer.
        if (! $livewire instanceof HasTable || ! $livewire instanceof HasActions || ! $livewire->getTable()->hasQuery()) {
            return;
        }
        abort_unless($action->shouldAuthorizeIndividualRecords(), 403);

        if ($action instanceof ExportBulkAction) {
            // Filament exports default to raw IDs, but our individual authorization callback needs fresh models.
            $action->fetchSelectedRecords();
        }

        if ($livewire->getDefaultActionIndividualRecordAuthorizationResponseResolver($action) !== null
            && self::usesFilteredBulkSelection($action)) {
            // Stock delete, force-delete and restore consume Filament's filtered collection.
            $action->fetchSelectedRecords();

            return;
        }

        // Filament clears explicit keys when switching to select-all. A custom callback may read those
        // keys directly, so an inconsistent client state must never bypass their authorization.
        $tracking = property_exists($livewire, 'isTrackingDeselectedTableRecords') && $livewire->isTrackingDeselectedTableRecords === true;
        $selected = self::keys(property_exists($livewire, 'selectedTableRecords') ? $livewire->selectedTableRecords : null);
        self::keys(property_exists($livewire, 'deselectedTableRecords') ? $livewire->deselectedTableRecords : null);
        abort_if($tracking && $selected !== [], 403);

        // Custom callbacks can consume raw keys, including keys omitted by the table's visibility or relation query.
        // Require the complete explicit selection to resolve before allowing any effect.
        $resolved = [];
        // Finish each bounded SELECT before authorization opens another query on the same PDO.
        $selectionQuery = $livewire->getSelectedTableRecordsQuery();
        $selectionQuery->getQuery()->useWritePdo();
        $selectionQuery->each(function (Model $record) use ($action, $livewire, &$resolved): void {
            abort_unless($action->getIndividualRecordAuthorizationResponse($record)->allowed(), 403);
            $resolved[] = $livewire->getTableRecordKey($record);
        }, 100);

        if (! $tracking) {
            abort_unless(count(array_diff($selected, $resolved)) === 0, 403);
        }
    }

    /**
     * Checks hooks that Filament runs before ActionCalling, while the explicit selection is still available.
     *
     * @param  array<mixed>  $params
     */
    public static function beforeCall(object $component, string $method, array $params): void
    {
        if (! in_array($method, ['mountAction', 'callMountedAction'], true)
            || (! $component instanceof ResourcePage && ! $component instanceof RelationManager)) {
            return;
        }
        $context = FilamentContext::serving();
        $resource = FilamentContext::resourceOf($component);

        if ($context?->enforced() !== true || $resource === null || $context->excludes('resources', $resource)) {
            return;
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

            try {
                $action = $component->getAction([
                    ...($component->mountedActions ?? []),
                    ['name' => $name, 'arguments' => $arguments, 'context' => $actionContext],
                ], isMounting: false);
            } catch (ActionNotResolvableException) {
                return;
            }
        } else {
            $action = $component->getMountedAction();
        }

        if ($action instanceof BulkAction && self::hasHooks($action, self::EARLY_BULK_HOOKS)) {
            (new self)($action);
        }
    }

    /** @return list<string> */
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

    /** The callback is still Filament's and has no custom process or lifecycle hooks that can consume raw keys. */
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

    /** @param list<string> $hooks */
    private static function hasHooks(Action $action, array $hooks): bool
    {
        return array_any($hooks, fn (string $hook): bool => new ReflectionProperty($action, $hook)->getValue($action) !== null);
    }

    /** Create and replicate save through the owner relationship, so they are an update of that owner. */
    private static function writesOwnerRow(Action $action): bool
    {
        return $action instanceof CreateAction || $action instanceof ReplicateAction;
    }

    /** Whether the action links or unlinks the record of another resource to the record that owns the relation. */
    private static function changesRelation(Action $action): bool
    {
        return $action instanceof AttachAction || $action instanceof AssociateAction || $action instanceof DetachAction || $action instanceof DetachBulkAction
            || $action instanceof DissociateAction || $action instanceof DissociateBulkAction;
    }

    /**
     * Changing a relation changes the record that owns it: that is `update` of the owner, whatever the user may read, or
     * the ability the relation manager declares for it.
     * Attaching or associating also needs the related records to be readable; the records offered are filtered to
     * the visible ones by the plugin.
     *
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

        if (! ($context !== null && $context->enforced() && ! $context->excludes('resources', $owner[0]))) {
            $ownerQuery = $ownerRecord->newQuery();
            $ownerQuery->getQuery()->useWritePdo();
            $fresh = $ownerQuery->find($ownerRecord->getKey());

            if (! $fresh instanceof Model || $fresh::class !== $owner[0]::getModel()) {
                return Response::deny();
            }

            $ownerRecord = $fresh;
        }

        $response = FilamentGate::resource($owner[0], FilamentContext::relationAbility($livewire::class), $ownerRecord);

        if (! $response->allowed() || ! $action instanceof AttachAction && ! $action instanceof AssociateAction) {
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

        return match ($name) {
            'edit' => 'update',
            'revoke' => 'delete',
            'why', 'why_grant' => 'view',
            default => $name,
        };
    }

    private static function exports(Action $action): bool
    {
        return $action instanceof ExportAction || $action instanceof ExportBulkAction;
    }
}
