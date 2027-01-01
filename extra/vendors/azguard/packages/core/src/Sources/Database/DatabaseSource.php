<?php

declare(strict_types=1);

namespace AzGuard\Sources\Database;

use AzGuard\Catalog\Internal\PanelCatalog;
use AzGuard\Catalog\PermissionDefinition;
use AzGuard\Changes\Change;
use AzGuard\Changes\ChangeEffect;
use AzGuard\Changes\ChangeResult;
use AzGuard\Changes\EffectKind;
use AzGuard\Changes\GrantFilter;
use AzGuard\Changes\GrantRecord;
use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Sources\AssignmentScopeSelection;
use AzGuard\Contracts\Sources\ChecksHealth;
use AzGuard\Contracts\Sources\DescribesSchema;
use AzGuard\Contracts\Sources\FencesReads;
use AzGuard\Contracts\Sources\FiltersQueries;
use AzGuard\Contracts\Sources\PanelAwareSource;
use AzGuard\Contracts\Sources\ProvidesGrants;
use AzGuard\Contracts\Sources\ProvidesPermissions;
use AzGuard\Contracts\Sources\ProvidesRoleGrants;
use AzGuard\Contracts\Sources\SourceDescription;
use AzGuard\Contracts\Sources\Volatility;
use AzGuard\Diagnostics\Internal\Checks\DecisionFieldsInMeta;
use AzGuard\Diagnostics\Internal\Checks\GrantsDead;
use AzGuard\Diagnostics\Internal\Checks\ModelColumns;
use AzGuard\Diagnostics\Internal\Checks\RolesOrphaned;
use AzGuard\Exceptions\Authorization\InvalidSourceContributionException;
use AzGuard\Exceptions\Changes\PanelNotWritableException;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Exceptions\Storage\StorageMismatchException;
use AzGuard\Exceptions\Storage\UnsupportedDirectWriteException;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Decision\StateToken;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\IdentityCodec;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Kernel\Internal\PrimaryReadContext;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\Panel;
use AzGuard\Panels\Reads;
use AzGuard\Panels\TransactionReads;
use AzGuard\Schema\Field;
use AzGuard\Schema\FieldTarget;
use AzGuard\Sources\Database\Internal\ActionWriter;
use AzGuard\Sources\Database\Internal\DatabaseAuthorityReader;
use AzGuard\Sources\Database\Internal\DatabaseGrantInventory;
use AzGuard\Sources\Database\Internal\GrantRows;
use AzGuard\Sources\Database\Internal\GrantWriter;
use AzGuard\Sources\Database\Internal\LockedReads;
use AzGuard\Sources\Database\Internal\StorageHealth;
use AzGuard\Storage\Internal\Storage;
use AzGuard\Storage\Internal\StorageMutation;
use AzGuard\Storage\Internal\StorageReadSession;
use AzGuard\Storage\Internal\StorageRegistry;
use AzGuard\Storage\Models\Permission;
use AzGuard\Storage\Models\PermissionGrant;
use AzGuard\Storage\Models\RoleGrant;
use AzGuard\Storage\StorageDescriptor;
use Closure;
use DateTimeImmutable;
use Illuminate\Container\Container as LaravelContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use ReflectionClass;
use Throwable;

/**
 * Raw database assignments. Role expansion and qualification belong to the engine.
 */
#[Api(since: '1.0')]
final class DatabaseSource implements ChecksHealth, DescribesSchema, FencesReads, FiltersQueries, PanelAwareSource, ProvidesGrants, ProvidesPermissions, ProvidesRoleGrants
{
    /**
     * Subjects per IN list of {@see assignmentRowsMany()}, with up to 100 scope pairs (two bindings each) beside it:
     * below the bound-parameter limit of every supported driver (SQLite before 3.32 allows 999).
     */
    public const int ASSIGNMENT_SUBJECT_CHUNK = 500;

    private bool $onlyRoles = false;

    private bool $dynamic = false;

    private ?TransactionReads $sharedTransactionReads = null;

    private string|Storage $selectedStorage = 'default';

    /** @var array<string, class-string<Permission|PermissionGrant|RoleGrant>> */
    private array $selectedModels = [];

    /** @var array<string, list<string>> */
    private array $fields = ['role_grant' => [], 'permission_grant' => []];

    private ?string $panelId = null;

    private ?Container $services = null;

    private bool $useActiveContainer = false;

    #[Internal('Bind the panel factory container without capturing scoped services.')]
    public function bindServices(Container $container): void
    {
        $this->services = $container;
        $this->useActiveContainer = false;
    }

    private function services(): Container
    {
        if ($this->services !== null) {
            return PanelRegistry::activeContainer($this->services);
        }

        if ($this->useActiveContainer) {
            return LaravelContainer::getInstance();
        }

        throw new DefinitionException('Attach DatabaseSource to a panel before resolving its services.');
    }

    private function bindContext(EvaluationContext $context): void
    {
        $this->bindPanelServices($context->panel());
    }

    private function bindPanelServices(Panel $panel): void
    {
        $this->bindPanel($panel->id());

        if ($this->services === null) {
            $owner = $panel->ownerContainer();

            if ($owner !== null) {
                $this->services = $owner;
            } else {
                $this->useActiveContainer = true;
            }
        }
    }

    public static function make(): static
    {
        return new self;
    }

    public function rolesOnly(): static
    {
        $copy = clone $this;
        $copy->onlyRoles = true;

        return $copy;
    }

    public function dynamicPermissions(): static
    {
        $copy = clone $this;
        $copy->dynamic = true;

        return $copy;
    }

    /**
     * Recheck assignments on the primary handle in a Laravel-managed PostgreSQL transaction.
     * Locked reads order writes against revocation. Snapshot reads authorize immutable data only
     * and may observe an older grant. Neither mode publishes reads to shared or request caches.
     */
    public function withSharedTransactionReads(TransactionReads $mode = TransactionReads::Locked): static
    {
        $copy = clone $this;
        $copy->sharedTransactionReads = $mode;

        return $copy;
    }

    public function storage(string $storage): static
    {
        if ($storage === '') {
            throw new DefinitionException('DatabaseSource storage needs a name.');
        }
        $copy = clone $this;
        $copy->selectedStorage = $storage;

        return $copy;
    }

    #[Internal('A storage object that the registry does not hold, for tests and modules; hosts name a registered storage by id.')]
    public function usingStorage(object $storage): static
    {
        if (! $storage instanceof Storage) {
            throw new InvalidArgumentException('DatabaseSource::usingStorage requires an internal Storage instance.');
        }
        $copy = clone $this;
        $copy->selectedStorage = $storage;

        return $copy;
    }

    /** @param class-string<RoleGrant>|null $roleGrant
     * @param  class-string<PermissionGrant>|null  $permissionGrant
     * @param  class-string<Permission>|null  $permission
     */
    public function models(?string $roleGrant = null, ?string $permissionGrant = null, ?string $permission = null): static
    {
        $copy = clone $this;
        foreach (['role_grant' => [$roleGrant, RoleGrant::class], 'permission_grant' => [$permissionGrant, PermissionGrant::class], 'permission' => [$permission, Permission::class]] as $kind => [$class, $base]) {
            if ($class === null) {
                continue;
            }
            self::validateModel($class, $base);
            $copy->selectedModels[$kind] = $class;
        }

        return $copy;
    }

    /** @param list<string> $roleGrant
     * @param  list<string>  $permissionGrant
     */
    public function decisionFields(array $roleGrant = [], array $permissionGrant = []): static
    {
        $copy = clone $this;
        foreach (['role_grant' => $roleGrant, 'permission_grant' => $permissionGrant] as $kind => $names) {
            $names = self::validatedFieldNames($names);
            $copy->fields[$kind] = array_values(array_unique($names));
        }

        return $copy;
    }

    /** @param array<mixed> $names
     * @return list<string>
     */
    private static function validatedFieldNames(array $names): array
    {
        if (! array_is_list($names)) {
            throw new DefinitionException('Decision fields must be a list of field names.');
        }
        foreach ($names as $name) {
            if (! is_string($name) || $name === '') {
                throw new DefinitionException('Decision fields must be non-empty names.');
            }
        }

        return $names;
    }

    private static function validateModel(string $class, string $base): void
    {
        if (! is_a($class, $base, true) || ! new ReflectionClass($class)->isInstantiable()) {
            throw new StorageMismatchException("DatabaseSource model must be a concrete subclass of {$base}.");
        }
    }

    public function id(): string
    {
        return 'database';
    }

    public function isRolesOnly(): bool
    {
        return $this->onlyRoles;
    }

    public function isDynamic(): bool
    {
        return $this->dynamic;
    }

    public function volatility(): Volatility
    {
        return Volatility::Stable;
    }

    public function bindPanel(string $panel): void
    {
        if ($this->panelId !== null && $this->panelId !== $panel) {
            throw new DefinitionException('A DatabaseSource instance belongs to one panel.');
        }
        $this->panelId = $panel;
    }

    /**
     * Resolves the storage the source names and checks its models against it, so a misspelled storage or a model of
     * another table stops the boot instead of the first check.
     *
     * @throws InvalidConfigurationException when the storage is not registered
     * @throws StorageMismatchException when a model does not fit the storage
     */
    #[Internal]
    public function validateStorage(): void
    {
        $storage = $this->resolvedStorage();

        foreach (['role_grant', 'permission_grant', 'permission'] as $kind) {
            $storage->assertModel($kind, $this->selectedModels[$kind] ?? null);
        }
    }

    /** Stored grants the code no longer gives, decision fields kept in `meta` and columns the own models lack. */
    public function doctorChecks(): array
    {
        return [new RolesOrphaned($this), new GrantsDead($this), new DecisionFieldsInMeta($this), new ModelColumns($this)];
    }

    /** @return Storage */
    #[Internal('The storage the source reads and writes.')]
    public function boundStorage(): object
    {
        return $this->resolvedStorage();
    }

    /**
     * @return array<string, class-string>
     */
    #[Internal('The model class of each storage kind the source uses: its own one or the default of the configuration.')]
    public function storageModels(): array
    {
        return [...$this->services()->make(AzGuardConfig::class)->defaultModels(), ...$this->selectedModels];
    }

    #[Internal('Whether the connection of the storage has separate read hosts.')]
    public function hasReadHosts(): bool
    {
        return $this->resolvedStorage()->connection()->getRawReadPdo() !== null;
    }

    #[Internal('Whether a table of the storage exists, by its base name.')]
    public function hasTable(string $base): bool
    {
        return StorageHealth::missingTables($this->resolvedStorage(), [$base]) === [];
    }

    /**
     * @return list<TenantRef>
     */
    #[Internal('Tenants of the panel that hold permissions created at run time.')]
    public function dynamicTenants(Panel $panel): array
    {
        $this->bindPanelServices($panel);

        return $this->grantInventory()->dynamicTenants($panel);
    }

    /**
     * @return PanelCatalog
     *
     * @throws DefinitionException when a stored permission collides with the catalog
     */
    #[Internal('The catalog of the panel with the permissions the tenant created at run time.')]
    public function inspectCatalog(Panel $panel, TenantRef $tenant): object
    {
        $this->bindPanelServices($panel);

        return $this->grantInventory()->inspectCatalog($panel, $tenant);
    }

    /**
     * @return list<array{kind: 'role'|'permission', name: string, tenant: string, origin: string, rows: int}>
     */
    #[Internal('Stored grants of the panel the current code no longer gives, counted by tenant, origin and name, as the inspection of grants classifies them.')]
    public function orphanedGrants(Panel $panel, DateTimeImmutable $now): array
    {
        $this->bindPanelServices($panel);

        return $this->grantInventory()->orphanedGrants($panel, $now);
    }

    /**
     * @return list<array{kind: 'role'|'permission', type: string, rows: int}>
     */
    #[Internal('Stored grants of the panel whose subject type is the morph class of no subject model of the panel.')]
    public function unacceptedSubjects(Panel $panel): array
    {
        $this->bindPanelServices($panel);

        return $this->grantInventory()->unacceptedSubjects($panel);
    }

    /**
     * @return list<array{kind: string, field: string}>
     */
    #[Internal('Decision fields the source reads that the grant model or the panel keeps in `meta`.')]
    public function decisionFieldsInMeta(Panel $panel): array
    {
        $this->bindPanelServices($panel);

        return $this->grantInventory()->decisionFieldsInMeta($panel);
    }

    /**
     * @return list<array{table: string, model: class-string, columns: list<string>}>
     */
    #[Internal('Columns the grant models of the source declare outside `meta` that their tables lack.')]
    public function missingModelColumns(Panel $panel): array
    {
        $this->bindPanelServices($panel);

        return $this->grantInventory()->missingModelColumns($panel);
    }

    public function describe(Panel $panel, ?TenantRef $tenant = null): SourceDescription
    {
        $this->bindPanelServices($panel);

        return new SourceDescription(
            $this->id(),
            self::class,
            [ProvidesGrants::class, ProvidesRoleGrants::class, ProvidesPermissions::class, FencesReads::class, FiltersQueries::class, DescribesSchema::class],
            $this->dynamic,
            label: 'Database',
            fields: [
                FieldTarget::RoleGrant->value => $this->modelFields('role_grant'),
                FieldTarget::PermissionGrant->value => $this->onlyRoles ? [] : $this->modelFields('permission_grant'),
            ],
        );
    }

    /**
     * Fields the grant model of a kind declares, marked with the model as `GrantFields` marks them; no database read.
     *
     * @return list<Field>
     */
    private function modelFields(string $kind): array
    {
        $class = $this->selectedModels[$kind] ?? $this->services()->make(AzGuardConfig::class)->defaultModels()[$kind];

        if (! is_a($class, RoleGrant::class, true) && ! is_a($class, PermissionGrant::class, true)) {
            throw new StorageMismatchException('Storage model '.$class.' must be a grant model.');
        }
        $fields = [];

        foreach ($class::azguardFields() as $field) {
            $fields[] = $field->withContribution('model:'.$class);
        }

        return $fields;
    }

    /** @return iterable<PermissionDefinition> */
    public function permissions(Panel $panel, ?TenantRef $tenant = null): iterable
    {
        if (! $this->dynamic) {
            return [];
        }

        if ($tenant === null) {
            throw new DefinitionException('Dynamic permissions require an explicit tenant.');
        }

        $this->bindPanelServices($panel);
        $session = $this->readSession($panel->settings()->reads(), $panel->id());
        $fingerprint = $this->services()->make(PanelRegistry::class)->fingerprint($panel->id());
        $reader = $this->authorityReader();
        [, $rows] = $reader->consistently($session, $panel, $fingerprint, static fn (): array => $reader->permissionRows($session, $panel, $tenant));

        return GrantRows::permissionDefinitions($session, $panel, $tenant, $rows, $this->selectedModels['permission'] ?? null);
    }

    /** @return StorageReadSession */
    #[Internal('The engine retains this pinned handle for the complete Prepare/authority attempt.')]
    public function openReadSession(EvaluationContext $context): object
    {
        $this->bindContext($context);

        return $this->readSession($this->reads($context), $context->panel()->id());
    }

    private function readSession(Reads $reads, string $panel): StorageReadSession
    {
        return $this->resolvedStorage()->readSession($reads, $panel, $this->sharedTransactionReads);
    }

    private function reads(EvaluationContext $context): Reads
    {
        return $context instanceof PrimaryReadContext && $context->requiresPrimary()
            ? Reads::Primary
            : $context->panel()->settings()->reads();
    }

    /** @param StorageReadSession $session */
    #[Internal('Read both edges on the same attempt handle.')]
    public function readState(object $session, EvaluationContext $context): StateToken
    {
        return $this->authorityReader()->readState(self::assertSession($session), $context);
    }

    /**
     * @param  StorageReadSession  $session
     * @return list<PermissionDefinition>
     */
    #[Internal('Unfenced capability; the engine owns the surrounding whole-attempt fence.')]
    public function readPermissions(object $session, Panel $panel, TenantRef $tenant): array
    {
        return $this->authorityReader()->readPermissions(self::assertSession($session), $panel, $tenant);
    }

    /**
     * @param  StorageReadSession  $session
     * @return array{StateToken, list<PermissionDefinition>}
     */
    #[Internal('The dynamic catalog of the tenant at one state of the panel: raw rows read consistently, definitions built after the read.')]
    public function materializePermissions(object $session, EvaluationContext $context, TenantRef $tenant, ?StateToken $before = null): array
    {
        $session = self::assertSession($session);
        $this->bindContext($context);

        return $this->authorityReader()->materializePermissions($session, $context, $tenant, $before);
    }

    /**
     * @template T
     *
     * @param  Closure(Connection): T  $callback
     * @return T
     */
    #[Internal('Joint root helper; the public host facade is defined separately.')]
    public function withinAuthorityTransaction(Panel $panel, Closure $callback): mixed
    {
        $this->bindPanelServices($panel);

        return $this->resolvedStorage()->withinAuthorityTransaction($panel->id(), $callback);
    }

    /**
     * Applies one change the change pipeline validated, inside the active mutation of the bound panel.
     *
     * @throws UnsupportedDirectWriteException outside the pipeline or the mutation, or for a foreign panel
     * @throws PanelNotWritableException when a roles-only writer receives a permission grant or update, or a writer without
     *                                   `dynamicPermissions()` receives a change of a dynamic permission
     */
    public function apply(Change $change): ChangeResult
    {
        $panel = $this->panelId ?? throw new DefinitionException('Attach DatabaseSource to a panel before applying changes.');

        if (! $change->isFinal() || $change->panel !== $panel) {
            throw new UnsupportedDirectWriteException('DatabaseSource applies only changes the change pipeline validated for panel '.$panel.'.');
        }

        if ($change->type->isTouch()) {
            return $this->touch($change, $panel);
        }

        if ($change->isAction() && ! $this->dynamic) {
            throw new PanelNotWritableException('Panel '.$panel.' does not declare dynamic permissions.');
        }

        // A roles-only writer still removes a permission grant stored before it became roles-only: cleanup stays possible.
        if ($this->onlyRoles && ! $change->isAction() && ! $change->isRole() && ! $change->type->isRevocation()) {
            throw new PanelNotWritableException('Panel '.$panel.' stores role grants only.');
        }
        $storage = $this->resolvedStorage();
        $reads = $this->lockedReads($this->services()->make(PanelRegistry::class)->get($panel));

        return $change->isAction()
            ? new ActionWriter($storage->mutation($panel), $reads)->apply($change)
            : new GrantWriter($storage, $storage->mutation($panel), $reads)->apply($change);
    }

    /**
     * Raises the state version of the panel inside its active mutation: the only effect is an `Updated` one without a
     * record, which carries the version before the touch and the reason.
     */
    private function touch(Change $change, string $panel): ChangeResult
    {
        $reads = $this->lockedReads($this->services()->make(PanelRegistry::class)->get($panel));
        $previous = $reads->state()->version;
        $this->resolvedStorage()->mutation($panel)->touch($panel);
        $effect = new ChangeEffect(EffectKind::Updated, $change->type, null, null, strtolower((string) Str::ulid()), previousVersion: $previous, reason: $change->reason);

        return ChangeResult::written(null, [$effect], $reads->token(1),
            $change->correlationId() ?? throw new UnsupportedDirectWriteException('A change is applied by the change pipeline.'));
    }

    /**
     * @param  Closure(): void  $callback
     *
     * @throws UnsupportedDirectWriteException outside the active mutation of the panel
     */
    #[Internal('Runs `$callback` after the root commit that makes the active mutation of the panel durable; a rollback of that commit, a retry or a failed mutation drops it.')]
    public function afterCommit(Panel $panel, Closure $callback): void
    {
        $this->bindPanelServices($panel);
        $this->resolvedStorage()->mutation($panel->id())->afterCommit($callback);
    }

    /**
     * @param  Closure(): void  $callback
     */
    #[Internal('Runs `$callback` after the commit of the transaction the package itself holds open on the storage of the panel and returns true; returns false, running nothing, when no such transaction is active.')]
    public function afterAuthorityCommit(Closure $callback): bool
    {
        $storage = $this->resolvedStorage();

        if ($storage->authorityTransaction() === null) {
            return false;
        }
        $storage->connection()->afterCommit($callback);

        return true;
    }

    /**
     * @return StorageMutation
     *
     * @throws UnsupportedDirectWriteException outside the active mutation of the panel
     */
    #[Internal('The active mutation of the panel, for the participants of the change pipeline.')]
    public function mutation(Panel $panel): object
    {
        $this->bindPanelServices($panel);

        return $this->resolvedStorage()->mutation($panel->id());
    }

    #[Internal('What identifies the storage this source reads and writes.')]
    public function descriptor(): StorageDescriptor
    {
        if (! $this->selectedStorage instanceof Storage) {
            return $this->services()->make(StorageRegistry::class)->descriptor($this->selectedStorage);
        }
        $storage = $this->selectedStorage;

        return new StorageDescriptor($storage->id(), $storage->connectionName(), $storage->prefix(), $storage->hostKeys());
    }

    /**
     * @return list<TenantRef>
     */
    #[Internal('Tenants of the panel that still hold a grant whose expiry has passed; `$tenant` narrows to one.')]
    public function tenantsWithExpired(Panel $panel, ?TenantRef $tenant, DateTimeImmutable $now): array
    {
        $this->bindPanelServices($panel);

        return $this->grantInventory()->tenantsWithExpired($panel, $tenant, $now);
    }

    /**
     * @return list<TenantRef>
     */
    #[Internal('Tenants of the panel that hold a stored grant of the role key `$role`, in every origin.')]
    public function tenantsHolding(Panel $panel, string $role): array
    {
        $this->bindPanelServices($panel);

        return $this->grantInventory()->tenantsHolding($panel, $role);
    }

    #[Internal('How many grants of the panel expired by `$now`, in every origin; `$tenant` narrows to one. Counted for a dry run of the prune, never for a decision.')]
    public function countExpired(Panel $panel, ?TenantRef $tenant, DateTimeImmutable $now): int
    {
        $this->bindPanelServices($panel);

        return $this->grantInventory()->countExpired($panel, $tenant, $now);
    }

    /**
     * @return array<string, int>
     */
    #[Internal('Distinct subjects with a stored role grant that has not expired by `$now`, by role key, in the tenant and every origin and context. Read for listings, never for a decision.')]
    public function holderCounts(Panel $panel, TenantRef $tenant, DateTimeImmutable $now): array
    {
        $this->bindPanelServices($panel);

        return $this->grantInventory()->holderCounts($panel, $tenant, $now);
    }

    /**
     * @return list<string>
     */
    #[Internal('Origins of the stored grants of the subject in the tenant, of both kinds, sorted.')]
    public function grantOrigins(Panel $panel, TenantRef $tenant, SubjectRef $subject): array
    {
        $this->bindPanelServices($panel);

        return $this->grantInventory()->grantOrigins($panel, $tenant, $subject);
    }

    #[Internal('One stored grant by id inside the panel, tenant and origin, whatever its state, read on the primary outside any mutation; a foreign or malformed id is null.')]
    public function inspectGrant(Panel $panel, TenantRef $tenant, string $origin, string $id): ?GrantRecord
    {
        $this->bindPanelServices($panel);

        return $this->grantInventory()->inspectGrant($panel, $tenant, $origin, $id);
    }

    /**
     * @param  array{'role'|'permission', int}|null  $after
     * @return list<GrantRecord>
     */
    #[Internal('At most `$limit` stored grants of the panel, tenant and origin that match the filter after `$after`, expired and orphaned grants included as the filter asks.')]
    public function inspectGrants(Panel $panel, TenantRef $tenant, string $origin, GrantFilter $filter, ?array $after, DateTimeImmutable $now, int $limit): array
    {
        $this->bindPanelServices($panel);

        return $this->grantInventory()->inspectGrants($panel, $tenant, $origin, $filter, $after, $now, $limit);
    }

    /**
     * @param  'role'|'permission'  $kind
     * @return list<RoleGrant|PermissionGrant>
     */
    #[Internal('The stored grants of one kind of the subject inside the panel, tenant and origin as write-guarded models of the panel, in one context or in all contexts of the tenant, whatever their state.')]
    public function grantModels(Panel $panel, TenantRef $tenant, string $origin, string $kind, SubjectRef $subject, ?AssignmentScopeRef $context): array
    {
        $this->bindPanelServices($panel);

        return $this->grantInventory()->grantModels($panel, $tenant, $origin, $kind, $subject, $context);
    }

    /**
     * @return LockedReads
     *
     * @throws UnsupportedDirectWriteException outside the active mutation of the panel
     */
    #[Internal('Reads of the change pipeline under the panel lock of the active mutation.')]
    public function lockedReads(Panel $panel): object
    {
        $this->bindPanelServices($panel);
        $storage = $this->resolvedStorage();

        return new LockedReads($storage, $storage->mutation($panel->id()), $panel, $this->services()->make(PanelRegistry::class), $this->selectedModels, $this->dynamic);
    }

    #[Internal('Whether a transaction is already open on the writer connection; its commit is then not ours.')]
    public function inTransaction(): bool
    {
        return $this->resolvedStorage()->connection()->transactionLevel() > 0;
    }

    /** @template T
     * @param  Closure(): T  $callback
     * @return T
     */
    public function transaction(Closure $callback): mixed
    {
        $panel = $this->panelId ?? throw new DefinitionException('Attach DatabaseSource to a panel before opening its transaction.');

        return $this->resolvedStorage()->mutate($panel, static fn (): mixed => $callback());
    }

    public function state(Panel $panel, TenantRef $tenant): StateToken
    {
        $this->bindPanelServices($panel);
        $session = $this->readSession($panel->settings()->reads(), $panel->id());

        return $this->authorityReader()->token($session, $panel, $this->services()->make(PanelRegistry::class)->fingerprint($panel->id()));
    }

    /** @param list<AccessScope> $scopes
     * @return iterable<Grant>
     */
    public function grants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable
    {
        if ($this->onlyRoles || $scopes === []) {
            return [];
        }

        return $this->readContributions($subject, $scopes, $context)['grants'];
    }

    /** @param list<AccessScope> $scopes
     * @return iterable<RoleContribution>
     */
    public function roleGrants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable
    {
        if ($scopes === []) {
            return [];
        }

        return $this->readContributions($subject, $scopes, $context)['roles'];
    }

    /**
     * @param  list<AccessScope>  $scopes
     * @return array{state: StateToken, grants: list<Grant>, roles: list<RoleContribution>}
     */
    #[Internal('one whole-set fence for both capabilities.')]
    public function readContributions(SubjectRef $subject, array $scopes, EvaluationContext $context): array
    {
        $this->bindContext($context);
        [$state, $items] = $this->materializeAssignments($this->readSession($this->reads($context), $context->panel()->id()), $context, $subject, $scopes);

        return ['state' => $state, ...$items];
    }

    /**
     * @param  StorageReadSession  $session
     * @param  list<AccessScope>  $scopes
     * @return array{StateToken, array{grants: list<Grant>, roles: list<RoleContribution>}}
     */
    #[Internal('Both capabilities at one state of the panel: raw rows read consistently, contributions hydrated once after the read.')]
    public function materializeAssignments(object $session, EvaluationContext $context, SubjectRef $subject, array $scopes, ?StateToken $before = null): array
    {
        $session = self::assertSession($session);
        $this->bindContext($context);

        return $this->authorityReader()->materializeAssignments($session, $context, $subject, $scopes, $before);
    }

    /** @param StorageReadSession $session */
    #[Internal('Checks the models and fields of both assignment kinds before any read.')]
    public function prepareAssignments(object $session, EvaluationContext $context): void
    {
        $session = self::assertSession($session);
        $this->bindContext($context);
        $this->authorityReader()->prepareAssignments($session, $context);
    }

    /**
     * @param  StorageReadSession  $session
     * @param  list<AccessScope>  $scopes
     * @return array{permission_grant: list<array<string, mixed>>, role_grant: list<array<string, mixed>>}
     */
    #[Internal('Raw assignment rows of one subject on the session, inside the caller\'s consistent read: scopes in chunks of 100 pairs, plain arrays, no model or host code.')]
    public function assignmentRows(object $session, EvaluationContext $context, SubjectRef $subject, array $scopes): array
    {
        $session = self::assertSession($session);
        $this->bindContext($context);

        return $this->authorityReader()->assignmentRows($session, $context, $subject, $scopes);
    }

    /**
     * @param  StorageReadSession  $session
     * @param  array<int|string, SubjectRef>  $subjects
     * @param  list<AccessScope>  $scopes
     * @return array<int|string, array{permission_grant: list<array<string, mixed>>, role_grant: list<array<string, mixed>>}|Throwable>
     */
    #[Internal('The raw assignment rows of many subjects of one panel under the same scopes, as {@see assignmentRows()} returns them for each, in one statement per kind, subject type and chunk instead of one per subject and kind. A subject whose id is not a host key of the storage gets its error instead of rows; the others are unaffected.')]
    public function assignmentRowsMany(object $session, EvaluationContext $context, array $subjects, array $scopes): array
    {
        $session = self::assertSession($session);
        $this->bindContext($context);

        return $this->authorityReader()->assignmentRowsMany($session, $context, $subjects, $scopes);
    }

    /**
     * @param  StorageReadSession  $session
     * @param  array{permission_grant: list<array<string, mixed>>, role_grant: list<array<string, mixed>>}  $rows
     * @return array{grants: list<Grant>, roles: list<RoleContribution>}
     */
    #[Internal('Grants and role contributions of raw rows, built after the read committed.')]
    public function hydrateAssignments(object $session, EvaluationContext $context, SubjectRef $subject, array $rows): array
    {
        return $this->authorityReader()->hydrateAssignments(self::assertSession($session), $context, $subject, $rows);
    }

    public function contextsCovering(SubjectRef $subject, PermissionKey $key, string $contextType, EvaluationContext $context): AssignmentScopeSelection
    {
        IdentityCodec::assertTypeAlias($contextType);

        if ($key->panel() !== $context->panel()->id()) {
            throw new InvalidSourceContributionException('Selection permission belongs to another panel.');
        }

        $this->bindContext($context);

        return $this->materializeSelection($this->readSession($this->reads($context), $context->panel()->id()), $subject, $key, $contextType, $context)[1];
    }

    /**
     * @param  StorageReadSession  $session
     * @return array{StateToken, AssignmentScopeSelection}
     */
    #[Internal('The selection at one state of the panel: raw witnesses read consistently, hydrated after the read.')]
    public function materializeSelection(object $session, SubjectRef $subject, PermissionKey $key, string $contextType, EvaluationContext $context, ?StateToken $before = null): array
    {
        $session = self::assertSession($session);
        IdentityCodec::assertTypeAlias($contextType);

        if ($key->panel() !== $context->panel()->id()) {
            throw new InvalidSourceContributionException('Selection permission belongs to another panel.');
        }
        $this->bindContext($context);

        return $this->authorityReader()->materializeSelection($session, $subject, $key, $contextType, $context, $before);
    }

    /**
     * @template T
     *
     * @param  StorageReadSession  $session
     * @param  Closure(): T  $rows
     * @param  ?StateToken  $before  a state read on this session earlier, the start of the first attempt's fence
     * @return array{StateToken, T}
     */
    #[Internal('Raw rows read at one state of the panel, with that state. `$rows` reads plain rows on the session and nothing else (no model, event or host code). Without an open transaction the state and the rows are read in one snapshot transaction and never retried; inside tentative authority or a test baseline a bounded fence repeats the raw reads up to three times, then ConsistencyException.')]
    public function readConsistently(object $session, EvaluationContext $context, Closure $rows, ?StateToken $before = null, ?SubjectRef $subject = null): array
    {
        $session = self::assertSession($session);
        $this->bindContext($context);

        return $this->authorityReader()->readConsistently($session, $context, $rows, $before, $subject);
    }

    /** @param StorageReadSession $session */
    #[Internal('The observed state of one subject\'s grants: panel version, epoch, incarnation and the subject\'s revision, read in one statement.')]
    public function readObserved(object $session, EvaluationContext $context, SubjectRef $subject): StateToken
    {
        $session = self::assertSession($session);
        $this->bindContext($context);

        return $this->authorityReader()->readObserved($session, $context, $subject);
    }

    /**
     * @param  StorageReadSession  $session
     * @param  array<array-key, array{EvaluationContext, SubjectRef}>  $entries
     * @return array<array-key, StateToken> by the keys of $entries
     */
    #[Internal('The observed states of many subjects of this source\'s panel: {@see readObserved()} for a DecisionSet, one statement per subject type and {@see StorageReadSession::OBSERVED_CHUNK} subjects instead of one per subject.')]
    public function readObservedMany(object $session, array $entries): array
    {
        $session = self::assertSession($session);

        if ($entries === []) {
            return [];
        }
        foreach ($entries as [$context]) {
            $this->bindContext($context);
        }

        return $this->authorityReader()->readObservedMany($session, $this->panelId ?? '', $entries);
    }

    private function authorityReader(): DatabaseAuthorityReader
    {
        return new DatabaseAuthorityReader($this->resolvedStorage(), $this->id(), $this->onlyRoles, $this->dynamic, $this->selectedModels, $this->fields);
    }

    private function grantInventory(): DatabaseGrantInventory
    {
        $storage = $this->resolvedStorage();
        $reader = new DatabaseAuthorityReader($storage, $this->id(), $this->onlyRoles, $this->dynamic, $this->selectedModels, $this->fields);

        return new DatabaseGrantInventory($storage, $reader, $this->services(), $this->onlyRoles, $this->selectedModels, $this->fields);
    }

    private function resolvedStorage(): Storage
    {
        return $this->selectedStorage instanceof Storage ? $this->selectedStorage : $this->services()->make(StorageRegistry::class)->get($this->selectedStorage);
    }

    private static function assertSession(object $session): StorageReadSession
    {
        return $session instanceof StorageReadSession
            ? $session
            : throw new InvalidArgumentException('DatabaseSource requires an internal StorageReadSession instance.');
    }
}
