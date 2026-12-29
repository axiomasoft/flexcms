<?php

declare(strict_types=1);

namespace AzGuard\Sources\Database\Internal;

use AzGuard\Catalog\PermissionDefinition;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Sources\AssignmentScopeSelection;
use AzGuard\Exceptions\Authorization\ConsistencyException;
use AzGuard\Exceptions\Authorization\InvalidSourceContributionException;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Exceptions\Identity\InvalidIdentityException;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Decision\StateToken;
use AzGuard\Kernel\Grammar\PermissionGrammar;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\IdentityCodec;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\PermissionPattern;
use AzGuard\Kernel\Identity\RoleKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Kernel\Internal\Narrow;
use AzGuard\Panels\Panel;
use AzGuard\Schema\FieldTarget;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Storage\Internal\GrantFields;
use AzGuard\Storage\Internal\Schema\HostKeyColumns;
use AzGuard\Storage\Internal\Storage;
use AzGuard\Storage\Internal\StorageReadSession;
use AzGuard\Storage\Models\Permission;
use AzGuard\Storage\Models\PermissionGrant;
use AzGuard\Storage\Models\RoleGrant;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Packman\Attributes\Internal;
use Throwable;

/**
 * @internal Hot-path authorization reads, snapshot/retry fencing, and row hydration for DatabaseSource.
 *
 * @phpstan-type HydratorEntry array{model: Model, fields: GrantFields, fast: bool}
 */
#[Internal]
final readonly class DatabaseAuthorityReader
{
    /** @var list<string> */
    private const array ROLE_GRANT_COLUMNS = [
        'panel', 'subject_type', 'subject_id', 'tenant_key', 'tenant_type', 'tenant_id',
        'context_key', 'context_type', 'context_id', 'role', 'origin', 'expires_at',
    ];

    /** @var list<string> */
    private const array PERMISSION_GRANT_COLUMNS = [
        'panel', 'subject_type', 'subject_id', 'tenant_key', 'tenant_type', 'tenant_id',
        'context_key', 'context_type', 'context_id', 'permission', 'origin', 'expires_at',
    ];

    /**
     * @param  array<string, class-string<Permission|PermissionGrant|RoleGrant>>  $selectedModels
     * @param  array<string, list<string>>  $fields
     */
    public function __construct(
        private Storage $storage,
        private string $sourceId,
        private bool $onlyRoles,
        private bool $dynamic,
        private array $selectedModels,
        private array $fields,
    ) {}

    public function readState(StorageReadSession $session, EvaluationContext $context): StateToken
    {
        return $this->token($session, $context->panel(), $context->state()->fingerprint());
    }

    public function readObserved(StorageReadSession $session, EvaluationContext $context, SubjectRef $subject): StateToken
    {
        return $this->token($session, $context->panel(), $context->state()->fingerprint(), $subject);
    }

    /**
     * @param  array<array-key, array{EvaluationContext, SubjectRef}>  $entries
     * @return array<array-key, StateToken> by the keys of $entries
     */
    public function readObservedMany(StorageReadSession $session, string $panelId, array $entries): array
    {
        $ids = [];
        foreach ($entries as $n => [, $subject]) {
            $ids[$subject->type()][$n] = HostKeyColumns::canonical($this->storage->hostKeys(), $subject->id());
        }
        $tokens = [];
        foreach ($ids as $type => $byEntry) {
            [$state, $revisions] = $session->observedMany($panelId, $type, array_values($byEntry));
            foreach ($byEntry as $n => $id) {
                $panel = $entries[$n][0]->panel();
                $tokens[$n] = StateToken::of(
                    $this->storage->id(),
                    $panel->id(),
                    $state->incarnation ?? 'uninitialized',
                    $state->version ?? 0,
                    $panel->settings()->cacheGeneration(),
                    $entries[$n][0]->state()->fingerprint(),
                    $state->epoch ?? 0,
                    $revisions[$id] ?? 0,
                );
            }
        }

        return $tokens;
    }

    /**
     * @return list<PermissionDefinition>
     */
    public function readPermissions(StorageReadSession $session, Panel $panel, TenantRef $tenant): array
    {
        if (! $this->dynamic) {
            return [];
        }

        return GrantRows::permissionDefinitions($session, $panel, $tenant, $this->permissionRows($session, $panel, $tenant), $this->selectedModels['permission'] ?? null);
    }

    /**
     * @return array{StateToken, list<PermissionDefinition>}
     */
    public function materializePermissions(StorageReadSession $session, EvaluationContext $context, TenantRef $tenant, ?StateToken $before = null): array
    {
        if (! $this->dynamic) {
            return [$this->readState($session, $context), []];
        }
        [$state, $rows] = $this->readConsistently($session, $context, fn (): array => $this->permissionRows($session, $context->panel(), $tenant), $before);

        return [$state, GrantRows::permissionDefinitions($session, $context->panel(), $tenant, $rows, $this->selectedModels['permission'] ?? null)];
    }

    /** @return list<array<string, mixed>> */
    public function permissionRows(StorageReadSession $session, Panel $panel, TenantRef $tenant): array
    {
        $rows = [];
        foreach ($session->table('permissions')->where('panel', $panel->id())->where('tenant_key', $tenant->key())->get() as $row) {
            $rows[] = Narrow::row($row);
        }

        return $rows;
    }

    /** @return array<string, HydratorEntry> */
    public function prepareAssignments(StorageReadSession $session, EvaluationContext $context): array
    {
        $hydrators = [];

        if (! $this->onlyRoles) {
            $hydrators['permission_grant'] = $this->hydrator($session, 'permission_grant', $context);
        }
        $hydrators['role_grant'] = $this->hydrator($session, 'role_grant', $context);

        return $hydrators;
    }

    /**
     * @param  list<AccessScope>  $scopes
     * @param  array<string, HydratorEntry>|null  $hydrators
     * @return array{permission_grant: list<array<string, mixed>>, role_grant: list<array<string, mixed>>}
     */
    public function assignmentRows(StorageReadSession $session, EvaluationContext $context, SubjectRef $subject, array $scopes, ?array $hydrators = null): array
    {
        $rows = ['permission_grant' => [], 'role_grant' => []];
        foreach (['permission_grant', 'role_grant'] as $kind) {
            if ($kind === 'permission_grant' && $this->onlyRoles) {
                continue;
            }
            $columns = ($hydrators[$kind]['fast'] ?? false) ? self::projectedColumns($kind) : ['*'];
            foreach (array_chunk($scopes, 100) as $chunk) {
                $rows[$kind] = [...$rows[$kind], ...$this->rows($session, $kind, $subject, $chunk, $context, columns: $columns)];
            }
        }

        return $rows;
    }

    /**
     * @param  array<int|string, SubjectRef>  $subjects
     * @param  list<AccessScope>  $scopes
     * @return array<int|string, array{permission_grant: list<array<string, mixed>>, role_grant: list<array<string, mixed>>}|Throwable>
     */
    public function assignmentRowsMany(StorageReadSession $session, EvaluationContext $context, array $subjects, array $scopes): array
    {
        $scopes = self::validatedScopes($scopes);
        $hostKeys = $this->storage->hostKeys();
        [$result, $byType] = [[], []];
        foreach ($subjects as $member => $subject) {
            try {
                $byType[$subject->type()][HostKeyColumns::canonical($hostKeys, $subject->id())][] = $member;
                $result[$member] = ['permission_grant' => [], 'role_grant' => []];
            } catch (Throwable $error) {
                $result[$member] = $error;
            }
        }

        if ($scopes === []) {
            return $result;
        }
        $hydrators = $this->prepareAssignments($session, $context);
        foreach (['permission_grant', 'role_grant'] as $kind) {
            if ($kind === 'permission_grant' && $this->onlyRoles) {
                continue;
            }
            $columns = ($hydrators[$kind]['fast'] ?? false) ? self::projectedColumns($kind) : ['*'];
            foreach ($byType as $type => $members) {
                foreach (array_chunk(array_keys($members), DatabaseSource::ASSIGNMENT_SUBJECT_CHUNK) as $ids) {
                    foreach (array_chunk($scopes, 100) as $chunk) {
                        $query = $session->table($kind === 'role_grant' ? 'role_grants' : 'permission_grants')
                            ->where('panel', $context->panel()->id())
                            ->where('subject_type', $type)
                            ->whereIn('subject_id', array_map(static fn (int|string $id): int|string => HostKeyColumns::bound($hostKeys, $id), $ids));
                        self::applyScopePairs($query, $chunk);

                        // The same stable order as the per-subject read: contributions keep the order of their grants.
                        foreach ($query->orderBy('id')->get($columns) as $row) {
                            $row = Narrow::row($row);
                            $id = $row['subject_id'] ?? null;

                            foreach ((is_int($id) || is_string($id)) ? $members[(string) $id] ?? [] : [] as $member) {
                                $rows = $result[$member];

                                if (is_array($rows)) {
                                    $rows[$kind][] = $row;
                                    $result[$member] = $rows;
                                }
                            }
                        }
                    }
                }
            }
        }

        return $result;
    }

    /**
     * @param  array{permission_grant: list<array<string, mixed>>, role_grant: list<array<string, mixed>>}  $rows
     * @param  array<string, HydratorEntry>|null  $hydrators
     * @return array{grants: list<Grant>, roles: list<RoleContribution>}
     */
    public function hydrateAssignments(StorageReadSession $session, EvaluationContext $context, SubjectRef $subject, array $rows, ?array $hydrators = null): array
    {
        return [
            'grants' => $this->hydrate($session, 'permission_grant', $rows['permission_grant'], $subject, $context, $hydrators['permission_grant'] ?? null),
            'roles' => $this->hydrate($session, 'role_grant', $rows['role_grant'], $subject, $context, $hydrators['role_grant'] ?? null),
        ];
    }

    /**
     * @param  list<AccessScope>  $scopes
     * @return array{StateToken, array{grants: list<Grant>, roles: list<RoleContribution>}}
     */
    public function materializeAssignments(StorageReadSession $session, EvaluationContext $context, SubjectRef $subject, array $scopes, ?StateToken $before = null): array
    {
        $hydrators = $this->prepareAssignments($session, $context);
        [$state, $rows] = $this->readConsistently($session, $context, fn (): array => $this->assignmentRows($session, $context, $subject, $scopes, $hydrators), $before, $subject);

        return [$state, $this->hydrateAssignments($session, $context, $subject, $rows, $hydrators)];
    }

    /**
     * @return array{StateToken, AssignmentScopeSelection}
     */
    public function materializeSelection(StorageReadSession $session, SubjectRef $subject, PermissionKey $key, string $contextType, EvaluationContext $context, ?StateToken $before = null): array
    {
        IdentityCodec::assertTypeAlias($contextType);

        if ($key->panel() !== $context->panel()->id()) {
            throw new InvalidSourceContributionException('Selection permission belongs to another panel.');
        }
        $hydrators = $this->prepareAssignments($session, $context);
        $roleColumns = ($hydrators['role_grant']['fast'] ?? false) ? self::ROLE_GRANT_COLUMNS : ['*'];
        $grantColumns = ($hydrators['permission_grant']['fast'] ?? false) ? self::PERMISSION_GRANT_COLUMNS : ['*'];

        [$state, $rows] = $this->readConsistently($session, $context, function () use ($session, $subject, $contextType, $context, $roleColumns, $grantColumns): array {
            $roles = $this->rows($session, 'role_grant', $subject, [], $context, $contextType, $roleColumns);
            $grants = $this->onlyRoles ? [] : $this->rows($session, 'permission_grant', $subject, [], $context, $contextType, $grantColumns);

            if (count($roles) + count($grants) > 10000) {
                throw new InvalidSourceContributionException('Database selection exceeds the 10000 assignment witness budget.');
            }

            return ['role_grant' => $roles, 'permission_grant' => $grants];
        }, $before, $subject);

        $contributions = [
            ...$this->hydrate($session, 'role_grant', $rows['role_grant'], $subject, $context, $hydrators['role_grant'] ?? null),
            ...$this->hydrate($session, 'permission_grant', $rows['permission_grant'], $subject, $context, $hydrators['permission_grant'] ?? null),
        ];

        if (count($contributions) > 10000) {
            throw new InvalidSourceContributionException('Database selection exceeds the 10000 assignment witness budget.');
        }
        $refs = [];
        $everywhere = false;
        foreach ($contributions as $item) {
            $ref = $item->scope->context;

            if ($ref->isGlobal()) {
                $everywhere = true;

                continue;
            }
            $refs[$ref->key()] = $ref;
        }

        if ($contributions === []) {
            return [$state, AssignmentScopeSelection::nowhere()];
        }

        return [$state, $everywhere ? AssignmentScopeSelection::everywhere($contributions) : AssignmentScopeSelection::in(array_values($refs), $contributions)];
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $rows
     * @return array{StateToken, T}
     */
    public function readConsistently(StorageReadSession $session, EvaluationContext $context, Closure $rows, ?StateToken $before = null, ?SubjectRef $subject = null): array
    {
        return $this->consistently($session, $context->panel(), $context->state()->fingerprint(), $rows, $before, $subject);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $rows
     * @return array{StateToken, T}
     */
    public function consistently(
        StorageReadSession $session,
        Panel $panel,
        string $fingerprint,
        Closure $rows,
        ?StateToken $earlier = null,
        ?SubjectRef $subject = null,
        bool $allowSnapshot = true,
        string $failureMessage = 'DatabaseSource authority changed during all three read attempts.',
    ): array {
        if ($allowSnapshot && $session->canSnapshot()) {
            // One snapshot: the state is read inside it, never taken from an earlier autocommit read.
            return $session->snapshot(fn (): array => [$this->token($session, $panel, $fingerprint, $subject), $rows()]);
        }
        $earlier = $earlier !== null && ($subject === null) === ($earlier->subjectRevision() === null) ? $earlier : null;

        // Tentative authority (the panel is locked by this root) and a test baseline read inside an open transaction
        // of their own; they keep the bounded fence.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $before = $attempt === 0 && $earlier !== null ? $earlier : $this->token($session, $panel, $fingerprint, $subject);
            $result = $rows();

            if ($before->equals($this->token($session, $panel, $fingerprint, $subject))) {
                return [$before, $result];
            }
        }

        throw new ConsistencyException($failureMessage);
    }

    public function token(StorageReadSession $session, Panel $panel, string $fingerprint, ?SubjectRef $subject = null): StateToken
    {
        if ($subject === null) {
            [$state, $revision] = [$session->state($panel->id()), null];
        } else {
            [$state, $revision] = $session->observed($panel->id(), $subject->type(), HostKeyColumns::canonical($this->storage->hostKeys(), $subject->id()));
        }

        return StateToken::of(
            $this->storage->id(),
            $panel->id(),
            $state->incarnation ?? 'uninitialized',
            $state->version ?? 0,
            $panel->settings()->cacheGeneration(),
            $fingerprint,
            $state->epoch ?? 0,
            $revision,
        );
    }

    /**
     * Raw rows of one kind of assignment: plain arrays, no model, cast, event or host code. A consistent read repeats
     * or snapshots only this part.
     *
     * @param  list<AccessScope>  $scopes
     * @param  list<string>  $columns
     * @return list<array<string, mixed>>
     */
    private function rows(StorageReadSession $session, string $kind, SubjectRef $subject, array $scopes, EvaluationContext $context, ?string $contextType = null, array $columns = ['*']): array
    {
        $scopes = self::validatedScopes($scopes);
        $query = $session->table($kind === 'role_grant' ? 'role_grants' : 'permission_grants')
            ->where('panel', $context->panel()->id())
            ->where('subject_type', $subject->type())
            ->where('subject_id', HostKeyColumns::bound($this->storage->hostKeys(), $subject->id()));

        if ($contextType !== null) {
            $tenants = [$context->scope()->tenant->key()];

            if ($context->panel()->tenants()->globalRoles() !== []) {
                $tenants[] = TenantRef::global()->key();
            }
            $query->whereIn('tenant_key', array_unique($tenants))->where(static function (Builder $nested) use ($contextType): void {
                $nested->whereNull('context_type')->orWhere('context_type', $contextType);
            });
        } else {
            if ($scopes === []) {
                return [];
            }
            self::applyScopePairs($query, $scopes);
        }
        $rows = [];

        if ($contextType === null) {
            // A stable order on every engine: contributions keep the order of their grants.
            foreach ($query->orderBy('id')->get($columns) as $row) {
                $rows[] = Narrow::row($row);
            }

            return $rows;
        }
        // Visibility enumeration has an explicit budget; every raw witness survives ref deduplication.
        $selected = $query->orderBy('id')->limit(10001)->get($columns);

        if ($selected->count() > 10000) {
            throw new InvalidSourceContributionException('Database selection exceeds the 10000 assignment witness budget.');
        }
        foreach ($selected as $row) {
            $rows[] = Narrow::row($row);
        }

        return $rows;
    }

    /**
     * Constrains a query to any of the `(tenant_key, context_key)` scope pairs in one grouped predicate.
     *
     * @param  list<AccessScope>  $scopes
     */
    private static function applyScopePairs(Builder $query, array $scopes): void
    {
        $query->where(static function (Builder $nested) use ($scopes): void {
            foreach ($scopes as $scope) {
                $nested->orWhere(static fn (Builder $pair): Builder => $pair
                    ->where('tenant_key', $scope->tenant->key())
                    ->where('context_key', $scope->context->key()));
            }
        });
    }

    /**
     * The model, decision fields, and fast-path eligibility of a kind, resolved and validated before any row is read.
     *
     * @return HydratorEntry
     */
    private function hydrator(StorageReadSession $session, string $kind, EvaluationContext $context): array
    {
        $model = $session->model($kind, $this->selectedModels[$kind] ?? null);

        if (! $model instanceof RoleGrant && ! $model instanceof PermissionGrant) {
            throw new DefinitionException('Grant fields require a grant model.');
        }

        $target = $kind === 'role_grant' ? FieldTarget::RoleGrant : FieldTarget::PermissionGrant;
        $fields = GrantFields::fromGrantModel($model, $context->panel()->fields($target), $this->fields[$kind]);

        return [
            'model' => $model,
            'fields' => $fields,
            'fast' => self::canFastPath($kind, $model, $fields),
        ];
    }

    private static function canFastPath(string $kind, Model $model, GrantFields $fields): bool
    {
        $defaultClass = $kind === 'role_grant' ? RoleGrant::class : PermissionGrant::class;

        if ($model::class !== $defaultClass || $fields->decisionFields() !== []) {
            return false;
        }

        $dispatcher = $model::getEventDispatcher();

        return $dispatcher === null || ! $dispatcher->hasListeners('eloquent.retrieved: '.$defaultClass);
    }

    /** @return list<string> */
    private static function projectedColumns(string $kind): array
    {
        return $kind === 'role_grant' ? self::ROLE_GRANT_COLUMNS : self::PERMISSION_GRANT_COLUMNS;
    }

    /**
     * Contributions of raw rows, after the consistent read: models, casts and `retrieved` listeners run here once and
     * never cause a re-read; an exception here is a source error, not a consistency error.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  HydratorEntry|null  $prepared
     * @return ($kind is 'role_grant' ? list<RoleContribution> : list<Grant>)
     */
    private function hydrate(StorageReadSession $session, string $kind, array $rows, SubjectRef $subject, EvaluationContext $context, ?array $prepared = null): array
    {
        if ($rows === []) {
            return [];
        }
        $prepared ??= $this->hydrator($session, $kind, $context);

        if ($prepared['fast']) {
            return $this->hydrateFast($kind, $rows, $subject, $context->panel()->id());
        }

        $model = $prepared['model'];
        $fields = $prepared['fields'];
        $items = [];
        foreach ($rows as $row) {
            $assignment = $model->newFromBuilder($row);

            if (! $assignment instanceof RoleGrant && ! $assignment instanceof PermissionGrant) {
                throw new InvalidSourceContributionException('Invalid assignment model.');
            }

            if (! $assignment->subjectRef()->equals($subject) || $assignment->panel() !== $context->panel()->id()) {
                throw new InvalidSourceContributionException('Assignment identity differs from its query.');
            }
            $scope = AccessScope::in($assignment->tenantRef(), $assignment->assignmentScopeRef());
            $items[] = $assignment instanceof RoleGrant
                ? RoleContribution::of($assignment->roleKey(), $scope, $this->sourceId, $assignment->origin(), $assignment->expiresAt(), $fields->decisionValues($assignment))
                : Grant::of(PermissionPattern::of($assignment->panel(), $assignment->permissionKey()->local()), $this->sourceId, $scope, origin: $assignment->origin(), expiresAt: $assignment->expiresAt(), fields: $fields->decisionValues($assignment));
        }

        return $items;
    }

    /**
     * Direct raw-row hydration for unmodified default RoleGrant / PermissionGrant models without decision fields
     * or Eloquent retrieved listeners, enforcing identical identity, grammar, and host-key validation.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return ($kind is 'role_grant' ? list<RoleContribution> : list<Grant>)
     */
    private function hydrateFast(string $kind, array $rows, SubjectRef $subject, string $expectedPanel): array
    {
        $hostKeys = $this->storage->hostKeys();
        $expectedSubjectType = $subject->type();
        $expectedSubjectId = $subject->id();
        $globalTenant = TenantRef::global();
        $globalContext = AssignmentScopeRef::global();
        $globalScope = AccessScope::in($globalTenant, $globalContext);
        $items = [];

        foreach ($rows as $row) {
            $panel = self::rawString($row, 'panel');
            PermissionGrammar::assertPanelId($panel);

            $subjectType = self::rawString($row, 'subject_type');
            $subjectId = self::rawHostId($row, 'subject_id', $hostKeys);

            if ($subjectType !== $expectedSubjectType || $subjectId !== $expectedSubjectId) {
                SubjectRef::of($subjectType, $subjectId);

                throw new InvalidSourceContributionException('Assignment identity differs from its query.');
            }

            if ($panel !== $expectedPanel) {
                throw new InvalidSourceContributionException('Assignment identity differs from its query.');
            }

            $tenantType = self::rawString($row, 'tenant_type', true);
            $tenantId = self::rawHostId($row, 'tenant_id', $hostKeys, true);
            $tenant = $tenantType === null && $tenantId === null
                ? $globalTenant
                : TenantRef::of(
                    $tenantType ?? throw new InvalidIdentityException('Missing tenant type.'),
                    $tenantId ?? throw new InvalidIdentityException('Missing tenant id.'),
                );

            if ($tenant->key() !== self::rawString($row, 'tenant_key')) {
                throw new InvalidIdentityException('Tenant key does not match its reference.');
            }

            $contextType = self::rawString($row, 'context_type', true);
            $contextId = self::rawHostId($row, 'context_id', $hostKeys, true);
            $contextRef = $contextType === null && $contextId === null
                ? $globalContext
                : AssignmentScopeRef::of(
                    $contextType ?? throw new InvalidIdentityException('Missing context type.'),
                    $contextId ?? throw new InvalidIdentityException('Missing context id.'),
                );

            if ($contextRef->key() !== self::rawString($row, 'context_key')) {
                throw new InvalidIdentityException('Context key does not match its reference.');
            }

            $scope = ($tenant === $globalTenant && $contextRef === $globalContext) ? $globalScope : AccessScope::in($tenant, $contextRef);
            $origin = self::rawString($row, 'origin');
            $expiresRaw = self::rawString($row, 'expires_at', true);
            $expiresAt = $expiresRaw === null ? null : CarbonImmutable::parse($expiresRaw, 'UTC')->utc();

            if ($kind === 'role_grant') {
                $items[] = RoleContribution::of(RoleKey::of($panel, self::rawString($row, 'role')), $scope, $this->sourceId, $origin, $expiresAt);
            } else {
                $items[] = Grant::of(PermissionPattern::of($panel, self::rawString($row, 'permission')), $this->sourceId, $scope, origin: $origin, expiresAt: $expiresAt);
            }
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return ($nullable is true ? string|null : string)
     */
    private static function rawString(array $row, string $column, bool $nullable = false): ?string
    {
        $value = $row[$column] ?? null;

        if ($nullable && $value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidIdentityException('Invalid identity column '.$column.'.');
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return ($nullable is true ? string|null : string)
     */
    private static function rawHostId(array $row, string $column, string $hostKeys, bool $nullable = false): ?string
    {
        $value = $row[$column] ?? null;

        if ($nullable && $value === null) {
            return null;
        }

        if (! is_int($value) && ! is_string($value)) {
            throw new InvalidIdentityException('Invalid host key column '.$column.'.');
        }

        return HostKeyColumns::canonical($hostKeys, $value);
    }

    /**
     * @param  array<mixed>  $scopes
     * @return list<AccessScope>
     */
    private static function validatedScopes(array $scopes): array
    {
        if (! array_is_list($scopes)) {
            throw new InvalidSourceContributionException('Assignment scopes must be a list.');
        }
        foreach ($scopes as $scope) {
            if (! $scope instanceof AccessScope) {
                throw new InvalidSourceContributionException('Assignment scope must be AccessScope.');
            }
        }

        return $scopes;
    }
}
