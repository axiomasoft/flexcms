<?php

declare(strict_types=1);

namespace AzGuard\Sources\Database\Internal;

use AzGuard\Catalog\Internal\PanelCatalog;
use AzGuard\Changes\GrantFilter;
use AzGuard\Changes\GrantRecord;
use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Kernel\Internal\Narrow;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\Panel;
use AzGuard\Panels\Reads;
use AzGuard\Schema\Field;
use AzGuard\Schema\FieldTarget;
use AzGuard\Storage\Internal\Schema\HostKeyColumns;
use AzGuard\Storage\Internal\Storage;
use AzGuard\Storage\Internal\StorageReadSession;
use AzGuard\Storage\Models\Permission;
use AzGuard\Storage\Models\PermissionGrant;
use AzGuard\Storage\Models\RoleGrant;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Query\Builder;
use Packman\Attributes\Internal;

/**
 * @internal Administrative, CLI, and Doctor inventory and inspection queries over DatabaseSource storage.
 */
#[Internal]
final readonly class DatabaseGrantInventory
{
    /**
     * @param  array<string, class-string<Permission|PermissionGrant|RoleGrant>>  $selectedModels
     * @param  array<string, list<string>>  $fields
     */
    public function __construct(
        private Storage $storage,
        private DatabaseAuthorityReader $reader,
        private Container $services,
        private bool $onlyRoles,
        private array $selectedModels,
        private array $fields,
    ) {}

    /**
     * @return list<TenantRef>
     */
    public function dynamicTenants(Panel $panel): array
    {
        return $this->readPrimary($panel, static function (StorageReadSession $session) use ($panel): array {
            $found = [];
            foreach ($session->table('permissions')->where('panel', $panel->id())
                ->select('tenant_key', 'tenant_type', 'tenant_id')->distinct()->orderBy('tenant_key')->get() as $row) {
                $found[] = self::tenantOf($row);
            }

            return $found;
        });
    }

    public function inspectCatalog(Panel $panel, TenantRef $tenant): PanelCatalog
    {
        return $this->inspecting($panel, $tenant, static fn (GrantInspection $inspection): PanelCatalog => $inspection->catalog());
    }

    /**
     * @return list<array{kind: 'role'|'permission', name: string, tenant: string, origin: string, rows: int}>
     */
    public function orphanedGrants(Panel $panel, DateTimeImmutable $now): array
    {
        $partitions = $this->readPrimary($panel, static function (StorageReadSession $session) use ($panel): array {
            $found = [];
            foreach (['role_grants', 'permission_grants'] as $table) {
                foreach ($session->table($table)->where('panel', $panel->id())->select('tenant_key', 'tenant_type', 'tenant_id', 'origin')->distinct()->get() as $row) {
                    $found[Narrow::string($row->tenant_key, 'tenant_key')."\0".Narrow::string($row->origin, 'origin')] = [
                        self::tenantOf($row), Narrow::string($row->origin, 'origin'),
                    ];
                }
            }
            ksort($found, SORT_STRING);

            return array_values($found);
        });
        $found = [];

        foreach ($partitions as [$tenant, $origin]) {
            $orphans = $this->inspecting($panel, $tenant, static fn (GrantInspection $inspection): array => $inspection->orphans($tenant, $origin, $now));

            foreach ($orphans as $kind => $names) {
                foreach ($names as $name => $rows) {
                    $found[] = ['kind' => $kind, 'name' => $name, 'tenant' => $tenant->key(), 'origin' => $origin, 'rows' => $rows];
                }
            }
        }

        return $found;
    }

    /**
     * @return list<array{kind: 'role'|'permission', type: string, rows: int}>
     */
    public function unacceptedSubjects(Panel $panel): array
    {
        $accepted = array_map(static fn (string $model): string => (new $model)->getMorphClass(), $panel->subjectModels());

        return $this->readPrimary($panel, static function (StorageReadSession $session) use ($panel, $accepted): array {
            $found = [];

            foreach (['role', 'permission'] as $kind) {
                foreach ($session->table($kind.'_grants')->where('panel', $panel->id())->whereNotIn('subject_type', $accepted)
                    ->selectRaw('subject_type, count(*) as aggregate')->groupBy('subject_type')->orderBy('subject_type')->get() as $row) {
                    $found[] = ['kind' => $kind, 'type' => Narrow::string($row->subject_type, 'subject_type'), 'rows' => Narrow::int($row->aggregate, 'aggregate')];
                }
            }

            return $found;
        });
    }

    /**
     * @return list<array{kind: string, field: string}>
     */
    public function decisionFieldsInMeta(Panel $panel): array
    {
        $found = [];

        foreach ($this->declaredFields($panel) as $kind => $fields) {
            foreach ($this->fields[$kind] as $name) {
                if (($fields[$name] ?? null)?->isInMeta() === true) {
                    $found[] = ['kind' => $kind, 'field' => $name];
                }
            }
        }

        return $found;
    }

    /**
     * @return list<array{table: string, model: class-string, columns: list<string>}>
     */
    public function missingModelColumns(Panel $panel): array
    {
        $models = $this->storageModels();
        $found = [];

        foreach ($this->declaredFields($panel) as $kind => $fields) {
            $columns = array_values(array_map(static fn (Field $field): string => $field->name(), array_filter($fields, static fn (Field $field): bool => ! $field->isInMeta())));

            if ($columns === []) {
                continue;
            }
            $missing = StorageHealth::missingColumns($this->storage, $kind.'s', $columns);

            if ($missing !== []) {
                $found[] = ['table' => $this->storage->prefix().$kind.'s', 'model' => $models[$kind], 'columns' => $missing];
            }
        }

        return $found;
    }

    /**
     * @return list<TenantRef>
     */
    public function tenantsWithExpired(Panel $panel, ?TenantRef $tenant, DateTimeImmutable $now): array
    {
        return $this->readPrimary($panel, static function (StorageReadSession $session) use ($panel, $tenant, $now): array {
            $found = [];
            foreach (['role_grants', 'permission_grants'] as $table) {
                $query = $session->table($table)->where('panel', $panel->id())->whereNotNull('expires_at')
                    ->where('expires_at', '<=', $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));

                if ($tenant !== null) {
                    $query->where('tenant_key', $tenant->key());
                }
                foreach ($query->select('tenant_key', 'tenant_type', 'tenant_id')->distinct()->orderBy('tenant_key')->get() as $row) {
                    $found[Narrow::string($row->tenant_key, 'tenant_key')] = self::tenantOf($row);
                }
            }
            ksort($found, SORT_STRING);

            return array_values($found);
        });
    }

    /**
     * @return list<TenantRef>
     */
    public function tenantsHolding(Panel $panel, string $role): array
    {
        return $this->readPrimary($panel, static function (StorageReadSession $session) use ($panel, $role): array {
            $found = [];
            foreach ($session->table('role_grants')->where('panel', $panel->id())->where('role', $role)
                ->select('tenant_key', 'tenant_type', 'tenant_id')->distinct()->orderBy('tenant_key')->get() as $row) {
                $found[Narrow::string($row->tenant_key, 'tenant_key')] = self::tenantOf($row);
            }

            return array_values($found);
        });
    }

    public function countExpired(Panel $panel, ?TenantRef $tenant, DateTimeImmutable $now): int
    {
        return $this->readPrimary($panel, static function (StorageReadSession $session) use ($panel, $tenant, $now): int {
            $count = 0;
            foreach (['role_grants', 'permission_grants'] as $table) {
                $query = $session->table($table)->where('panel', $panel->id())->whereNotNull('expires_at')
                    ->where('expires_at', '<=', $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));

                if ($tenant !== null) {
                    $query->where('tenant_key', $tenant->key());
                }
                $count += $query->count();
            }

            return $count;
        });
    }

    /**
     * @return array<string, int>
     */
    public function holderCounts(Panel $panel, TenantRef $tenant, DateTimeImmutable $now): array
    {
        return $this->readPrimary($panel, static function (StorageReadSession $session) use ($panel, $tenant, $now): array {
            $holders = $session->table('role_grants')->where('panel', $panel->id())->where('tenant_key', $tenant->key())
                ->where(static fn (Builder $query): Builder => $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')))
                ->select('role', 'subject_type', 'subject_id')->distinct();
            $counts = [];
            foreach ($session->query()->fromSub($holders, 'holders')->select('role')->selectRaw('count(*) as holders')
                ->groupBy('role')->orderBy('role')->get() as $row) {
                $counts[Narrow::string($row->role, 'role')] = Narrow::int($row->holders, 'holders');
            }

            return $counts;
        });
    }

    /**
     * @return list<string>
     */
    public function grantOrigins(Panel $panel, TenantRef $tenant, SubjectRef $subject): array
    {
        return $this->readPrimary($panel, function (StorageReadSession $session) use ($panel, $tenant, $subject): array {
            $hostKeys = $this->storage->hostKeys();
            $origins = [];
            foreach (['role_grants', 'permission_grants'] as $table) {
                foreach ($session->table($table)->where('panel', $panel->id())->where('tenant_key', $tenant->key())
                    ->where('subject_type', $subject->type())->where('subject_id', HostKeyColumns::bound($hostKeys, $subject->id()))
                    ->distinct()->pluck('origin') as $origin) {
                    if (is_string($origin)) {
                        $origins[$origin] = true;
                    }
                }
            }
            $origins = array_keys($origins);
            sort($origins, SORT_STRING);

            return $origins;
        });
    }

    public function inspectGrant(Panel $panel, TenantRef $tenant, string $origin, string $id): ?GrantRecord
    {
        return $this->inspecting($panel, $tenant, static fn (GrantInspection $inspection): ?GrantRecord => $inspection->find($tenant, $origin, $id));
    }

    /**
     * @param  array{'role'|'permission', int}|null  $after
     * @return list<GrantRecord>
     */
    public function inspectGrants(Panel $panel, TenantRef $tenant, string $origin, GrantFilter $filter, ?array $after, DateTimeImmutable $now, int $limit): array
    {
        return $this->inspecting($panel, $tenant, static fn (GrantInspection $inspection): array => $inspection->page($tenant, $origin, $filter, $after, $now, $limit));
    }

    /**
     * @param  'role'|'permission'  $kind
     * @return list<RoleGrant|PermissionGrant>
     */
    public function grantModels(Panel $panel, TenantRef $tenant, string $origin, string $kind, SubjectRef $subject, ?AssignmentScopeRef $context): array
    {
        return $this->inspecting($panel, $tenant, static fn (GrantInspection $inspection): array => $inspection->models($kind, $tenant, $origin, $subject, $context));
    }

    /**
     * Runs a discovery or listing query on an initialized primary read snapshot when outside an active transaction.
     *
     * @template T
     *
     * @param  Closure(StorageReadSession): T  $read
     * @return T
     */
    private function readPrimary(Panel $panel, Closure $read): mixed
    {
        $session = $this->storage->readSession(Reads::Primary, $panel->id());

        return $session->canSnapshot()
            ? $session->snapshot(static fn (): mixed => $read($session))
            : $read($session);
    }

    /**
     * One read of stored grants on a pinned primary session between two equal state reads, with the catalog of the
     * tenant read on the same session; up to three attempts.
     *
     * @template T
     *
     * @param  Closure(GrantInspection): T  $read
     * @return T
     */
    private function inspecting(Panel $panel, TenantRef $tenant, Closure $read): mixed
    {
        $session = $this->storage->readSession(Reads::Primary, $panel->id());
        $registry = $this->services->make(PanelRegistry::class);
        $fingerprint = $registry->fingerprint($panel->id());

        [, $result] = $this->reader->consistently(
            $session,
            $panel,
            $fingerprint,
            function () use ($session, $panel, $tenant, $registry, $read): mixed {
                $catalog = $registry->catalog($panel->id())->withDynamic($this->reader->readPermissions($session, $panel, $tenant));

                return $read(new GrantInspection(
                    $session,
                    $this->storage->hostKeys(),
                    $panel,
                    $catalog,
                    $this->onlyRoles,
                    new GrantRows($session, $panel, $registry, $this->selectedModels),
                ));
            },
            allowSnapshot: $this->storage->hasTransactionInitializer(),
            failureMessage: 'Stored grants changed during all three inspection attempts.',
        );

        return $result;
    }

    /**
     * Fields of each grant kind the source writes: those of its model, then those of the panel, by name.
     *
     * @return array<'role_grant'|'permission_grant', array<string, Field>>
     */
    private function declaredFields(Panel $panel): array
    {
        $models = $this->storageModels();
        $declared = [];

        foreach (['role_grant' => FieldTarget::RoleGrant, 'permission_grant' => FieldTarget::PermissionGrant] as $kind => $target) {
            if ($kind === 'permission_grant' && $this->onlyRoles) {
                continue;
            }
            $class = $models[$kind];
            $fields = [];

            foreach ([...(is_a($class, RoleGrant::class, true) || is_a($class, PermissionGrant::class, true) ? $class::azguardFields() : []), ...$panel->fields($target)] as $field) {
                $fields[$field->name()] ??= $field;
            }
            $declared[$kind] = $fields;
        }

        return $declared;
    }

    /**
     * @return array<string, class-string>
     */
    private function storageModels(): array
    {
        return [...$this->services->make(AzGuardConfig::class)->defaultModels(), ...$this->selectedModels];
    }

    /** The tenant of a grant row: global without a tenant type. */
    private static function tenantOf(object $row): TenantRef
    {
        $type = property_exists($row, 'tenant_type') ? $row->tenant_type : null;

        return $type === null ? TenantRef::global()
            : TenantRef::of(Narrow::string($type, 'tenant_type'), Narrow::string(property_exists($row, 'tenant_id') ? $row->tenant_id : null, 'tenant_id'));
    }
}
