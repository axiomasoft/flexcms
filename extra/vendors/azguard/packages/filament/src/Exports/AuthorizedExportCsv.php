<?php

declare(strict_types=1);

namespace AzGuard\Filament\Exports;

use AnourValar\EloquentSerialize\Facades\EloquentSerializeFacade;
use AzGuard\Contracts\Subjects\AzGuardSubject;
use AzGuard\Facades\AzGuard;
use AzGuard\Filament\Internal\Authorization\FilamentContext;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Reads;
use AzGuard\Support\ModelKey;
use Filament\Actions\Exports\Jobs\ExportCsv;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Packman\Attributes\Api;
use Throwable;

/**
 * Writes a chunk of an export with only the rows the user of the export may still view.
 *
 * The query of an export is serialized when the export starts; Filament does not authorize the rows again. This job
 * keeps, of the keys of its chunk, those that the view permission of the resource still lets the user see, in the guard
 * panel that the job runs in (the panel of the request that started the export) and the tenant of the export. A missing
 * panel, permission, user or tenant writes no row.
 */
#[Api(since: '1.0')]
class AuthorizedExportCsv extends ExportCsv
{
    /** Option of an export with the guard panel, the view permission, the tenant and the model of its resource. */
    public const string OPTION = 'azguard';

    public function handle(): void
    {
        $this->records = $this->visibleRecords();

        if ($this->records === []) {
            return;
        }

        $query = EloquentSerializeFacade::unserialize($this->query);
        $query->getQuery()->useWritePdo();

        $authority = $this->options[self::OPTION] ?? null;

        if (! is_array($authority) || $query->getModel()::class !== ($authority['model'] ?? null)) {
            return;
        }
        $this->query = EloquentSerializeFacade::serialize($query);
        parent::handle();
    }

    /**
     * @return array<mixed>
     */
    private function visibleRecords(): array
    {
        $authority = $this->options[self::OPTION] ?? null;
        $panel = AzGuard::currentPanel();
        $userQuery = $this->export->user();
        $userQuery->getBaseQuery()->useWritePdo();
        $user = $userQuery->getResults();

        if (! is_array($authority) || ! is_string($authority['panel'] ?? null) || ! is_string($authority['permission'] ?? null)
            || ! is_string($authority['model'] ?? null) || ! is_subclass_of($authority['model'], Model::class)
            || $panel?->id() !== $authority['panel'] || ! $user instanceof Model || ! $user instanceof AzGuardSubject) {
            Log::warning('AzGuard: an export chunk has no authority to check its rows again; it writes none.', ['export' => $this->export->getKey()]);

            return [];
        }
        $access = AzGuard::panel($panel->id());

        if ($access->definition()->settings()->reads() !== Reads::Primary) {
            return [];
        }

        if (! array_key_exists('tenant', $authority)) {
            return [];
        }
        $tenant = $authority['tenant'];

        if (is_array($tenant) && is_string($tenant['type'] ?? null) && (is_string($tenant['id'] ?? null) || is_int($tenant['id'] ?? null))) {
            $access = $access->inTenant(TenantRef::of($tenant['type'], $tenant['id']));
        } elseif ($tenant !== null) {
            return [];
        }

        try {
            $subject = FilamentContext::identity($access->definition(), $user);
        } catch (Throwable $error) {
            Log::warning('AzGuard: an export chunk could not resolve its subject; it writes none.', ['export' => $this->export->getKey(), 'exception' => $error::class]);

            return [];
        }

        if (! $access->definition()->accepts($subject)) {
            return [];
        }
        $this->export->setRelation('user', $user);
        $model = new $authority['model'];
        $keys = [];
        foreach ($this->records as $key) {
            if ((is_int($key) || is_string($key)) && ModelKey::canHold($model, (string) $key)) {
                $keys[] = (string) $key;
            }
        }

        if ($keys === []) {
            return [];
        }
        $modelQuery = $model->newQuery();
        $modelQuery->getQuery()->useWritePdo();
        $query = $access->visibility()->visibleTo($access->definition(), $modelQuery, $subject,
            $authority['permission'], $access->scope());
        $visible = [];
        $hasResolver = $access->definition()->subjectResolver() !== null;
        foreach (ModelKey::where($query, $keys)->get() as $record) {
            $request = AccessRequest::for($subject, PermissionKey::of($panel->id(), $authority['permission']))->on(null, $record);

            if (! $hasResolver) {
                $request = $request->withSubjectModel($user);
            }

            if ($access->decide($request)->allowed()) {
                $key = $record->getKey();

                if (is_int($key) || is_string($key)) {
                    $visible[] = (string) $key;
                }
            }
        }

        return array_values(array_filter($this->records, static fn (mixed $key): bool => (is_int($key) || is_string($key)) && in_array((string) $key, $visible, true)));
    }
}
