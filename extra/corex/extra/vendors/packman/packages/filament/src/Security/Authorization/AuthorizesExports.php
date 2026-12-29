<?php

declare(strict_types=1);

namespace Packman\Filament\Security\Authorization;

use Filament\Actions\ExportAction;
use Filament\Actions\ExportBulkAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;
use Packman\Filament\Contracts\FilamentSurfaceGate;
use Packman\Filament\Internal\Surface\DefaultFilamentSurfaceGate;
use Packman\Filament\Internal\Surface\FilamentContext;
use Throwable;

/**
 * Verifies primary reads, fresh user state, and per-row view authorization before an export starts in an enforced panel.
 */
#[Internal]
final class AuthorizesExports
{
    public function __invoke(object $action): void
    {
        if (! $action instanceof ExportAction && ! $action instanceof ExportBulkAction) {
            return;
        }

        $context = FilamentContext::serving();

        if ($context === null || ! $context->enforced()) {
            return;
        }

        $livewire = $action->getLivewire();
        $owner = null;

        if ($livewire instanceof RelationManager) {
            $owner = FilamentContext::ownerOf($livewire);

            if ($owner === null) {
                abort(403);
            }

            if ($context->excludes('resources', $owner[0])) {
                return;
            }

            if ($owner[1]::class !== $owner[0]::getModel() || $owner[1]->getKey() === null) {
                abort(403);
            }
        }

        $resource = FilamentContext::resourceOf($livewire);

        if ($resource === null) {
            if ($livewire instanceof ResourcePage && $context->excludes('resources', $livewire::getResource())) {
                return;
            }

            abort(403);
        }

        if ($context->excludes('resources', $resource)) {
            return;
        }

        $authorized = false;

        try {
            if (! FilamentGate::canExport()) {
                abort(403);
            }

            $user = Filament::auth()->user();
            $fresh = null;

            if ($user instanceof Model) {
                $userQuery = $user->newQuery();
                $userQuery->getQuery()->useWritePdo();
                $fresh = $userQuery->whereKey($user->getKey())->first();
            }

            if ($fresh instanceof Model && $livewire instanceof HasTable) {
                Filament::auth()->setUser($fresh);
                $surfaceGate = self::surfaceGate();

                if ($surfaceGate instanceof DefaultFilamentSurfaceGate && ! $surfaceGate->checkGuardPanel($context->plugin, 'view', $fresh)) {
                    abort(403);
                }

                if ($owner !== null) {
                    $ownerRecord = $owner[1];

                    if (! $surfaceGate instanceof DefaultFilamentSurfaceGate) {
                        $ownerQuery = $ownerRecord->newQuery();
                        $ownerQuery->getQuery()->useWritePdo();
                        $freshOwner = $ownerQuery->whereKey($ownerRecord->getKey())->first();

                        if (! $freshOwner instanceof Model || $freshOwner::class !== $owner[0]::getModel()) {
                            abort(403);
                        }

                        $ownerRecord = $freshOwner;
                    }

                    if (! $surfaceGate->authorizeResource($owner[0], 'view', $ownerRecord, $context->plugin)->allowed()) {
                        abort(403);
                    }
                }

                $query = $action instanceof ExportBulkAction
                    ? $livewire->getSelectedTableRecordsQuery()
                    : $livewire->getTableQueryForExport();
                $query->getQuery()->useWritePdo();

                if ($query->getModel()::class === $resource::getModel()) {
                    $authorized = true;

                    (clone $query)->chunkById(100, static function ($records) use ($resource, $context, $fresh, $surfaceGate, &$authorized): bool {
                        if ($records->isEmpty()) {
                            return true;
                        }

                        if (! $surfaceGate instanceof DefaultFilamentSurfaceGate) {
                            foreach ($records as $record) {
                                if (! $surfaceGate->authorizeResource($resource, 'view', $record, $context->plugin)->allowed()) {
                                    $authorized = false;

                                    return false;
                                }
                            }

                            return true;
                        }

                        $first = $records->first();

                        /** @var list<int|string> $keys */
                        $keys = [];

                        foreach ($records as $record) {
                            $key = $record->getKey();

                            if (! is_a($record, $resource::getModel(), true) || (! is_int($key) && ! is_string($key))) {
                                $authorized = false;

                                return false;
                            }

                            $keys[] = $key;
                        }

                        $freshQuery = $first->newQuery();
                        $freshQuery->getQuery()->useWritePdo();

                        /** @var array<int|string, Model> $freshByKey */
                        $freshByKey = [];

                        foreach ($freshQuery->whereKey(array_values(array_unique($keys)))->get() as $freshRecord) {
                            $freshKey = $freshRecord->getKey();

                            if (is_int($freshKey) || is_string($freshKey)) {
                                $freshByKey[$freshKey] = $freshRecord;
                            }
                        }

                        foreach ($keys as $key) {
                            $freshRecord = $freshByKey[$key] ?? null;

                            if (! $freshRecord instanceof Model || ! $surfaceGate->authorizeFreshRecord($resource, 'view', $freshRecord, $context, $fresh)->allowed()) {
                                $authorized = false;

                                return false;
                            }
                        }

                        return true;
                    });
                }
            }
        } catch (Throwable) {
            $authorized = false;
        }

        abort_unless($authorized, 403);
    }

    private static function surfaceGate(): FilamentSurfaceGate
    {
        return resolve(FilamentSurfaceGate::class);
    }
}
