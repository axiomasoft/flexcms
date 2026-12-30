<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Database;

use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use LogicException;

/**
 * Deterministic PostgreSQL 19 4-command InitPlan RLS policy builder.
 * Strictly product-neutral: all schema, table, column, GUC, role, and visibility
 * function names are parameterized and validated against strict SQL identifier regexes.
 */
final readonly class RlsPolicyBuilder
{
    private const string IDENT_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/';

    /** C12: literal dot separator strictly escaped (`\.`) between GUC namespace and key. */
    private const string GUC_PATTERN = '/\A[a-z][a-z0-9_]{0,31}\.[a-z][a-z0-9_]{0,62}\z/';

    private const string FN_CALL_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\.[a-z_][a-z0-9_]{0,62}\(\)\z/';

    private const int MAX_POLICY_PREFIX_LENGTH = 56;

    private string $schema;

    /**
     * @param  list<string>  $runtimeRoles
     * @param  list<string>  $writerRoles
     */
    public function __construct(
        private ConnectionInterface $db,
        string $schema,
        private ?string $table = null,
        private ?string $policyPrefix = null,
        private array $runtimeRoles = [],
        private array $writerRoles = [],
        private ?string $maintenanceRole = null,
        private ?string $selectPredicate = null,
        private ?string $insertPredicate = null,
        private ?string $updateUsingPredicate = null,
        private ?string $updateCheckPredicate = null,
        private ?string $deletePredicate = null,
        private bool $isWormOrRo = false,
        private bool $isAppendOnlyWorm = false,
        private bool $isReadOnlyForRuntime = false,
        private bool $allowDelete = true,
        private bool $isLeafPartition = false,
        private ?string $denyGuardGuc = null,
    ) {
        $this->schema = self::assertIdentifier($schema, 'schema');
    }

    public function schema(): string
    {
        return $this->schema;
    }

    public static function assertValidGucName(string $gucName): string
    {
        return self::assertGucName($gucName);
    }

    public static function gucUuidExpr(string $gucName): string
    {
        $guc = self::assertGucName($gucName);

        return "(SELECT NULLIF(pg_catalog.current_setting('{$guc}', true), '')::uuid)";
    }

    public static function gucUuidFallbackExpr(string $primaryGuc, string $fallbackGuc): string
    {
        $primary = self::assertGucName($primaryGuc);
        $fallback = self::assertGucName($fallbackGuc);

        return "(SELECT COALESCE(NULLIF(pg_catalog.current_setting('{$primary}', true), ''), NULLIF(pg_catalog.current_setting('{$fallback}', true), ''))::uuid)";
    }

    public static function gucTextExpr(string $gucName): string
    {
        $guc = self::assertGucName($gucName);

        return "(SELECT NULLIF(pg_catalog.current_setting('{$guc}', true), ''))";
    }

    public static function gucUuidArrayExpr(string $gucName): string
    {
        $guc = self::assertGucName($gucName);

        return "(SELECT COALESCE(NULLIF(pg_catalog.current_setting('{$guc}', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[]";
    }

    public function forTable(string $table, ?string $policyPrefix = null): self
    {
        $validTable = self::assertIdentifier($table, 'table');
        $validPrefix = $policyPrefix !== null ? self::assertIdentifier($policyPrefix, 'policyPrefix') : $validTable;
        self::assertPolicyPrefixLength($validPrefix);

        return new self(
            db: $this->db,
            schema: $this->schema,
            table: $validTable,
            policyPrefix: $validPrefix,
            runtimeRoles: $this->runtimeRoles,
            writerRoles: $this->writerRoles,
            maintenanceRole: $this->maintenanceRole,
            denyGuardGuc: $this->denyGuardGuc,
        );
    }

    /**
     * Binds explicit non-privileged runtime/worker roles for all 4 command-specific policies.
     * Rejects PUBLIC and administrative roles (`*_owner`, `*_migrator`, `*_maintenance`).
     *
     * @param  list<string>  $roles
     */
    public function forRuntimeRoles(array $roles): self
    {
        if ($roles === []) {
            throw new InvalidArgumentException('Runtime role list must not be empty; TO PUBLIC policies are forbidden.');
        }

        $validated = [];
        foreach ($roles as $role) {
            $valid = self::assertNonPrivilegedRole($role, 'runtimeRole');
            $validated[] = $valid;
        }
        $validated = array_values(array_unique($validated));

        return $this->withState(runtimeRoles: $validated);
    }

    /**
     * Binds explicit maintenance role receiving GRANT MAINTAIN and strictly one `FOR ALL` policy.
     */
    public function withMaintenanceRole(string $role): self
    {
        $valid = self::assertIdentifier($role, 'maintenanceRole');
        if (! str_ends_with($valid, '_maintenance')) {
            throw new InvalidArgumentException(sprintf(
                'Maintenance role "%s" must end with "_maintenance".',
                $valid,
            ));
        }

        return $this->withState(maintenanceRole: $valid);
    }

    /**
     * Optionally binds a GUC name used to wrap fail-closed `false` predicates in an InitPlan check.
     */
    public function withDenyGuardGuc(?string $gucName): self
    {
        $valid = $gucName !== null ? self::assertGucName($gucName) : null;

        return $this->withState(denyGuardGuc: $valid);
    }

    /**
     * Configures account/tenant-root scoped InitPlan predicates (`"col" = (SELECT ...)`).
     */
    public function accountScoped(string $accountColumn, string $accountGuc): self
    {
        $col = sprintf('"%s"', self::assertIdentifier($accountColumn, 'accountColumn'));
        $expr = self::gucUuidExpr($accountGuc);
        $predicate = sprintf('(%s = %s)', $col, $expr);

        return $this->withCombinedPredicates($predicate, $predicate, $predicate, $predicate, $predicate);
    }

    /**
     * Configures hierarchical scope InitPlan predicates (read = active or visible set; write = active scope).
     */
    public function scoped(
        string $scopeColumn,
        string $activeScopeGuc,
        string $visibleScopesGuc,
        string $modeGuc,
        bool $nullableScope = false,
        ?string $visibleScopesFunctionCall = null,
        ?string $activeScopeFallbackGuc = null,
    ): self {
        $validColumn = self::assertIdentifier($scopeColumn, 'scopeColumn');
        $activeExpr = $activeScopeFallbackGuc !== null
            ? self::gucUuidFallbackExpr($activeScopeGuc, $activeScopeFallbackGuc)
            : self::gucUuidExpr($activeScopeGuc);
        $modeExpr = self::gucTextExpr($modeGuc);
        $visibleExpr = self::gucUuidArrayExpr($visibleScopesGuc);
        if ($visibleScopesFunctionCall !== null) {
            $validFn = self::assertFunctionCall($visibleScopesFunctionCall);
            $visibleExpr = sprintf('(SELECT %s)::uuid[]', $validFn);
        }

        $quotedColumn = sprintf('"%s"', $validColumn);
        $multiScopeExpr = sprintf(
            "(%s IN ('holding', 'holding_all', 'holding_subtree', 'subtree') AND %s = ANY(%s))",
            $modeExpr,
            $quotedColumn,
            $visibleExpr,
        );

        $readPredicate = $nullableScope
            ? sprintf('(%s IS NULL OR %s = %s OR %s)', $quotedColumn, $quotedColumn, $activeExpr, $multiScopeExpr)
            : sprintf('(%s = %s OR %s)', $quotedColumn, $activeExpr, $multiScopeExpr);

        $writePredicate = $nullableScope
            ? sprintf(
                '((%s IS NOT NULL OR %s IS NOT NULL) AND %s IS NOT DISTINCT FROM %s)',
                $activeExpr,
                $modeExpr,
                $quotedColumn,
                $activeExpr,
            )
            : sprintf('(%s = %s)', $quotedColumn, $activeExpr);

        return $this->withCombinedPredicates($readPredicate, $writePredicate, $writePredicate, $writePredicate, $writePredicate);
    }

    /**
     * Product-neutral alias for `scoped()`.
     */
    public function companyScoped(
        string $scopeColumn,
        string $activeScopeGuc,
        string $visibleScopesGuc,
        string $modeGuc,
        bool $nullableScope = false,
        ?string $visibleScopesFunctionCall = null,
        ?string $activeScopeFallbackGuc = null,
    ): self {
        return $this->scoped(
            scopeColumn: $scopeColumn,
            activeScopeGuc: $activeScopeGuc,
            visibleScopesGuc: $visibleScopesGuc,
            modeGuc: $modeGuc,
            nullableScope: $nullableScope,
            visibleScopesFunctionCall: $visibleScopesFunctionCall,
            activeScopeFallbackGuc: $activeScopeFallbackGuc,
        );
    }

    /**
     * Restricts UPDATE/DELETE mutations to a worker holding a matching lease token GUC.
     */
    public function workerLeaseScoped(
        string $leaseColumn,
        string $leaseGuc,
        string $workerRole,
        bool $uuidLease = false,
    ): self {
        $col = sprintf('"%s"', self::assertIdentifier($leaseColumn, 'leaseColumn'));
        $validWorker = self::assertNonPrivilegedRole($workerRole, 'workerRole');
        $gucExpr = $uuidLease ? self::gucUuidExpr($leaseGuc) : self::gucTextExpr($leaseGuc);
        $leasePredicate = sprintf("(current_user = '%s' AND %s = %s)", $validWorker, $col, $gucExpr);

        return $this->withCombinedPredicates(
            select: null,
            insert: null,
            updateUsing: $leasePredicate,
            updateCheck: $leasePredicate,
            delete: $leasePredicate,
        );
    }

    /**
     * Enforces WORM append-only posture (`SELECT` + `INSERT` only; `UPDATE` and `DELETE` fail closed).
     */
    public function appendOnlyWorm(): self
    {
        return $this->withState(
            isWormOrRo: true,
            isAppendOnlyWorm: true,
            allowDelete: false,
        );
    }

    /**
     * Enforces read-only posture for runtime roles; optional `$writerRoles` (e.g. worker) may `INSERT`/`UPDATE`.
     *
     * @param  list<string>  $writerRoles
     */
    public function readOnlyForRuntime(array $writerRoles = [], bool $allowDelete = false): self
    {
        $validatedWriters = [];
        foreach ($writerRoles as $role) {
            $validatedWriters[] = self::assertNonPrivilegedRole($role, 'writerRole');
        }
        $validatedWriters = array_values(array_unique($validatedWriters));

        return $this->withState(
            writerRoles: $validatedWriters,
            isWormOrRo: true,
            isReadOnlyForRuntime: true,
            allowDelete: $allowDelete,
        );
    }

    /**
     * Controls whether the `FOR DELETE` policy permits deletion (when false, emits fail-closed deny).
     */
    public function allowDelete(bool $allow = true): self
    {
        return $this->withState(allowDelete: $allow);
    }

    /**
     * Configures a leaf range partition: revokes all privileges from runtime/worker roles,
     * installs 4 fail-closed policies (`SELECT`/`INSERT`/`UPDATE`/`DELETE`), and grants `MAINTAIN` to maintenance.
     */
    public function asLeafPartition(): self
    {
        return $this->withState(
            isWormOrRo: true,
            isLeafPartition: true,
            allowDelete: false,
        );
    }

    /**
     * Overrides specific command predicates (for advanced tables with custom InitPlan predicates).
     */
    public function withCustomPredicates(
        ?string $select = null,
        ?string $insert = null,
        ?string $updateUsing = null,
        ?string $updateCheck = null,
        ?string $delete = null,
    ): self {
        return $this->withState(
            selectPredicate: $select ?? $this->selectPredicate,
            insertPredicate: $insert ?? $this->insertPredicate,
            updateUsingPredicate: $updateUsing ?? $this->updateUsingPredicate,
            updateCheckPredicate: $updateCheck ?? $this->updateCheckPredicate,
            deletePredicate: $delete ?? $this->deletePredicate,
        );
    }

    /**
     * Builds deterministic DDL statements for the fluent table configuration:
     * ENABLE/FORCE RLS, REVOKE PUBLIC/TRUNCATE, least-privilege DML + MAINTAIN grants,
     * strictly 4 command-specific InitPlan policies (`TO <explicit roles>`), and 1 `FOR ALL TO <maintenance>` policy.
     *
     * @return list<string>
     */
    public function buildTableStatements(): array
    {
        if ($this->table === null || $this->policyPrefix === null) {
            throw new LogicException('Call forTable() before buildTableStatements().');
        }
        if ($this->runtimeRoles === []) {
            throw new LogicException('Call forRuntimeRoles() before buildTableStatements(); TO PUBLIC is forbidden.');
        }

        $qualifiedTable = sprintf('"%s"."%s"', $this->schema, $this->table);
        $runtimeRoleSql = self::formatRoleList($this->runtimeRoles);
        $writerRoles = $this->writerRoles !== [] ? $this->writerRoles : $this->runtimeRoles;
        $writerRoleSql = self::formatRoleList($writerRoles);
        $denyExpr = $this->denyPredicate();

        $statements = [
            sprintf('ALTER TABLE %s ENABLE ROW LEVEL SECURITY;', $qualifiedTable),
            sprintf('ALTER TABLE %s FORCE ROW LEVEL SECURITY;', $qualifiedTable),
            sprintf('REVOKE ALL ON TABLE %s FROM PUBLIC;', $qualifiedTable),
            sprintf('REVOKE ALL ON TABLE %s FROM %s;', $qualifiedTable, $runtimeRoleSql),
        ];

        if ($this->writerRoles !== []) {
            $extraWriters = array_values(array_diff($this->writerRoles, $this->runtimeRoles));
            if ($extraWriters !== []) {
                $statements[] = sprintf('REVOKE ALL ON TABLE %s FROM %s;', $qualifiedTable, self::formatRoleList($extraWriters));
            }
        }

        if (! $this->isLeafPartition) {
            if ($this->isAppendOnlyWorm) {
                $statements[] = sprintf('GRANT SELECT, INSERT ON TABLE %s TO %s;', $qualifiedTable, $runtimeRoleSql);
            } elseif ($this->isReadOnlyForRuntime) {
                $readOnlyRoles = array_values(array_diff($this->runtimeRoles, $this->writerRoles));
                if ($readOnlyRoles !== []) {
                    $statements[] = sprintf('GRANT SELECT ON TABLE %s TO %s;', $qualifiedTable, self::formatRoleList($readOnlyRoles));
                }
                if ($this->writerRoles !== []) {
                    $writerPrivs = $this->allowDelete ? 'SELECT, INSERT, UPDATE, DELETE' : 'SELECT, INSERT, UPDATE';
                    $statements[] = sprintf('GRANT %s ON TABLE %s TO %s;', $writerPrivs, $qualifiedTable, $writerRoleSql);
                }
            } else {
                $privs = $this->allowDelete ? 'SELECT, INSERT, UPDATE, DELETE' : 'SELECT, INSERT, UPDATE';
                $statements[] = sprintf('GRANT %s ON TABLE %s TO %s;', $privs, $qualifiedTable, $runtimeRoleSql);
            }
        }

        if ($this->maintenanceRole !== null) {
            $maintPrivs = ($this->isLeafPartition || $this->isAppendOnlyWorm)
                ? 'SELECT, MAINTAIN'
                : 'SELECT, INSERT, UPDATE, DELETE, MAINTAIN';
            $statements[] = sprintf(
                'GRANT %s ON TABLE %s TO "%s";',
                $maintPrivs,
                $qualifiedTable,
                $this->maintenanceRole,
            );
        }

        $selectPolicy = self::assertIdentifier($this->policyPrefix.'_select', 'selectPolicy');
        $insertPolicy = self::assertIdentifier($this->policyPrefix.'_insert', 'insertPolicy');
        $updatePolicy = self::assertIdentifier($this->policyPrefix.'_update', 'updatePolicy');
        $deletePolicy = self::assertIdentifier($this->policyPrefix.'_delete', 'deletePolicy');

        if ($this->isLeafPartition) {
            $statements[] = sprintf(
                'CREATE POLICY "%s" ON %s AS PERMISSIVE FOR SELECT TO %s USING (%s);',
                $selectPolicy,
                $qualifiedTable,
                $runtimeRoleSql,
                $denyExpr,
            );
            $statements[] = sprintf(
                'CREATE POLICY "%s" ON %s AS PERMISSIVE FOR INSERT TO %s WITH CHECK (%s);',
                $insertPolicy,
                $qualifiedTable,
                $runtimeRoleSql,
                $denyExpr,
            );
            $statements[] = sprintf(
                'CREATE POLICY "%s" ON %s AS PERMISSIVE FOR UPDATE TO %s USING (%s) WITH CHECK (%s);',
                $updatePolicy,
                $qualifiedTable,
                $runtimeRoleSql,
                $denyExpr,
                $denyExpr,
            );
            $statements[] = sprintf(
                'CREATE POLICY "%s" ON %s AS PERMISSIVE FOR DELETE TO %s USING (%s);',
                $deletePolicy,
                $qualifiedTable,
                $runtimeRoleSql,
                $denyExpr,
            );
        } else {
            if ($this->selectPredicate === null || $this->insertPredicate === null
                || $this->updateUsingPredicate === null || $this->updateCheckPredicate === null
                || $this->deletePredicate === null) {
                throw new LogicException('Configure scope predicates via scoped()/accountScoped()/withCustomPredicates() before buildTableStatements().');
            }

            $allSelectRoles = self::formatRoleList(array_values(array_unique([...$this->runtimeRoles, ...$this->writerRoles])));
            $writeTargetRoles = $this->isReadOnlyForRuntime && $this->writerRoles !== []
                ? $writerRoleSql
                : $runtimeRoleSql;

            $insertExpr = ($this->isReadOnlyForRuntime && $this->writerRoles === []) ? $denyExpr : $this->insertPredicate;
            $updateUsingExpr = ($this->isAppendOnlyWorm || ($this->isReadOnlyForRuntime && $this->writerRoles === []))
                ? $denyExpr
                : $this->updateUsingPredicate;
            $updateCheckExpr = ($this->isAppendOnlyWorm || ($this->isReadOnlyForRuntime && $this->writerRoles === []))
                ? $denyExpr
                : $this->updateCheckPredicate;
            $deleteExpr = (! $this->allowDelete || $this->isAppendOnlyWorm || ($this->isReadOnlyForRuntime && $this->writerRoles === []))
                ? $denyExpr
                : $this->deletePredicate;
            $deleteTargetRoles = ($deleteExpr === $denyExpr) ? $allSelectRoles : $writeTargetRoles;

            $statements[] = sprintf(
                'CREATE POLICY "%s" ON %s AS PERMISSIVE FOR SELECT TO %s USING (%s);',
                $selectPolicy,
                $qualifiedTable,
                $allSelectRoles,
                $this->selectPredicate,
            );
            $statements[] = sprintf(
                'CREATE POLICY "%s" ON %s AS PERMISSIVE FOR INSERT TO %s WITH CHECK (%s);',
                $insertPolicy,
                $qualifiedTable,
                $writeTargetRoles,
                $insertExpr,
            );
            $statements[] = sprintf(
                'CREATE POLICY "%s" ON %s AS PERMISSIVE FOR UPDATE TO %s USING (%s) WITH CHECK (%s);',
                $updatePolicy,
                $qualifiedTable,
                $this->isWormOrRo && $updateUsingExpr === $denyExpr ? $allSelectRoles : $writeTargetRoles,
                $updateUsingExpr,
                $updateCheckExpr,
            );
            $statements[] = sprintf(
                'CREATE POLICY "%s" ON %s AS PERMISSIVE FOR DELETE TO %s USING (%s);',
                $deletePolicy,
                $qualifiedTable,
                $deleteTargetRoles,
                $deleteExpr,
            );
        }

        if ($this->maintenanceRole !== null) {
            $maintPolicy = self::assertIdentifier($this->policyPrefix.'_maint', 'maintPolicy');
            $statements[] = sprintf(
                'CREATE POLICY "%s" ON %s AS PERMISSIVE FOR ALL TO "%s" USING (true) WITH CHECK (true);',
                $maintPolicy,
                $qualifiedTable,
                $this->maintenanceRole,
            );
        }

        return $statements;
    }

    /**
     * Applies the fluent table RLS specification directly to the bound connection.
     */
    public function applyToTable(): void
    {
        $this->apply($this->buildTableStatements());
    }

    /**
     * Generates ENABLE + FORCE RLS and strictly 4 per-command InitPlan policies
     * (SELECT, INSERT, UPDATE, DELETE) with validated identifiers and GUC expressions.
     *
     * @param  list<string>  $runtimeRoles
     * @return list<string>
     */
    public static function enforceScopedRls(
        string $schema,
        string $table,
        string $scopeColumn,
        string $activeScopeGuc,
        string $visibleScopesGuc,
        string $modeGuc,
        bool $nullableScope = false,
        ?string $policyPrefix = null,
        ?string $visibleScopesFunctionCall = null,
        array $runtimeRoles = [],
        ?string $maintenanceRole = null,
    ): array {
        $validSchema = self::assertIdentifier($schema, 'schema');
        $validTable = self::assertIdentifier($table, 'table');
        $validColumn = self::assertIdentifier($scopeColumn, 'scopeColumn');
        $prefix = $policyPrefix !== null
            ? self::assertIdentifier($policyPrefix, 'policyPrefix')
            : $validTable;

        self::assertPolicyPrefixLength($prefix);

        $activeExpr = self::gucUuidExpr($activeScopeGuc);
        $modeExpr = self::gucTextExpr($modeGuc);
        $visibleExpr = self::gucUuidArrayExpr($visibleScopesGuc);
        if ($visibleScopesFunctionCall !== null) {
            $validFn = self::assertFunctionCall($visibleScopesFunctionCall);
            $visibleExpr = sprintf('(SELECT %s)::uuid[]', $validFn);
        }

        $qualifiedTable = sprintf('"%s"."%s"', $validSchema, $validTable);
        $quotedColumn = sprintf('"%s"', $validColumn);

        $multiScopeExpr = sprintf(
            "(%s IN ('holding', 'holding_all', 'holding_subtree', 'subtree') AND %s = ANY(%s))",
            $modeExpr,
            $quotedColumn,
            $visibleExpr,
        );

        $readPredicate = $nullableScope
            ? sprintf('(%s IS NULL OR %s = %s OR %s)', $quotedColumn, $quotedColumn, $activeExpr, $multiScopeExpr)
            : sprintf('(%s = %s OR %s)', $quotedColumn, $activeExpr, $multiScopeExpr);

        $writePredicate = $nullableScope
            ? sprintf(
                '((%s IS NOT NULL OR %s IS NOT NULL) AND %s IS NOT DISTINCT FROM %s)',
                $activeExpr,
                $modeExpr,
                $quotedColumn,
                $activeExpr,
            )
            : sprintf('%s = %s', $quotedColumn, $activeExpr);

        $selectPolicy = self::assertIdentifier($prefix.'_select', 'selectPolicy');
        $insertPolicy = self::assertIdentifier($prefix.'_insert', 'insertPolicy');
        $updatePolicy = self::assertIdentifier($prefix.'_update', 'updatePolicy');
        $deletePolicy = self::assertIdentifier($prefix.'_delete', 'deletePolicy');

        $toClause = '';
        if ($runtimeRoles !== []) {
            $validRoles = [];
            foreach ($runtimeRoles as $role) {
                $validRoles[] = self::assertNonPrivilegedRole($role, 'runtimeRole');
            }
            $toClause = ' TO '.self::formatRoleList(array_values(array_unique($validRoles)));
        }

        $statements = [
            sprintf('ALTER TABLE %s ENABLE ROW LEVEL SECURITY;', $qualifiedTable),
            sprintf('ALTER TABLE %s FORCE ROW LEVEL SECURITY;', $qualifiedTable),
            sprintf('CREATE POLICY "%s" ON %s FOR SELECT%s USING (%s);', $selectPolicy, $qualifiedTable, $toClause, $readPredicate),
            sprintf('CREATE POLICY "%s" ON %s FOR INSERT%s WITH CHECK (%s);', $insertPolicy, $qualifiedTable, $toClause, $writePredicate),
            sprintf('CREATE POLICY "%s" ON %s FOR UPDATE%s USING (%s) WITH CHECK (%s);', $updatePolicy, $qualifiedTable, $toClause, $writePredicate, $writePredicate),
            sprintf('CREATE POLICY "%s" ON %s FOR DELETE%s USING (%s);', $deletePolicy, $qualifiedTable, $toClause, $writePredicate),
        ];

        if ($maintenanceRole !== null) {
            $validMaint = self::assertIdentifier($maintenanceRole, 'maintenanceRole');
            if (! str_ends_with($validMaint, '_maintenance')) {
                throw new InvalidArgumentException(sprintf('Maintenance role "%s" must end with "_maintenance".', $validMaint));
            }
            $maintPolicy = self::assertIdentifier($prefix.'_maint', 'maintPolicy');
            $statements[] = sprintf('GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON TABLE %s TO "%s";', $qualifiedTable, $validMaint);
            $statements[] = sprintf('CREATE POLICY "%s" ON %s AS PERMISSIVE FOR ALL TO "%s" USING (true) WITH CHECK (true);', $maintPolicy, $qualifiedTable, $validMaint);
        }

        return $statements;
    }

    /**
     * Alias for enforceScopedRls() preserving parameterized, product-neutral scope bindings.
     *
     * @param  list<string>  $runtimeRoles
     * @return list<string>
     */
    public static function enforceCompanyScopedRls(
        string $schema,
        string $table,
        string $scopeColumn,
        string $activeScopeGuc,
        string $visibleScopesGuc,
        string $modeGuc,
        bool $nullableScope = false,
        ?string $policyPrefix = null,
        ?string $visibleScopesFunctionCall = null,
        array $runtimeRoles = [],
        ?string $maintenanceRole = null,
    ): array {
        return self::enforceScopedRls(
            $schema,
            $table,
            $scopeColumn,
            $activeScopeGuc,
            $visibleScopesGuc,
            $modeGuc,
            $nullableScope,
            $policyPrefix,
            $visibleScopesFunctionCall,
            $runtimeRoles,
            $maintenanceRole,
        );
    }

    /**
     * Executes a list of DDL statements on the bound migration connection.
     *
     * @param  list<string>  $statements
     */
    public function apply(array $statements): void
    {
        foreach ($statements as $sql) {
            $this->db->statement($sql);
        }
    }

    /**
     * Applies 4-command InitPlan RLS policies (and optional table + maintenance grants) directly on the bound connection.
     *
     * @param  list<string>  $runtimeRoles
     */
    public function applyScopedRls(
        string $table,
        string $scopeColumn,
        string $activeScopeGuc,
        string $visibleScopesGuc,
        string $modeGuc,
        bool $nullableScope = false,
        ?string $policyPrefix = null,
        ?string $visibleScopesFunctionCall = null,
        array $runtimeRoles = [],
        ?string $maintenanceRole = null,
    ): void {
        $statements = self::enforceScopedRls(
            $this->schema,
            $table,
            $scopeColumn,
            $activeScopeGuc,
            $visibleScopesGuc,
            $modeGuc,
            $nullableScope,
            $policyPrefix,
            $visibleScopesFunctionCall,
            $runtimeRoles,
            $maintenanceRole,
        );

        $this->apply($statements);

        if ($runtimeRoles !== []) {
            $qualifiedTable = sprintf('"%s"."%s"', $this->schema, self::assertIdentifier($table, 'table'));
            $this->db->statement(sprintf('REVOKE ALL ON TABLE %s FROM PUBLIC;', $qualifiedTable));
            foreach ($runtimeRoles as $role) {
                $validRole = self::assertNonPrivilegedRole($role, 'runtimeRole');
                $this->db->statement(sprintf(
                    'GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE %s TO "%s";',
                    $qualifiedTable,
                    $validRole,
                ));
            }
        }
    }

    /**
     * Generates and optionally applies PostgreSQL 19 4+4 InitPlan FORCE RLS policies
     * for a vertical-owned table: 4 PERMISSIVE tenant/scope policies + 4 RESTRICTIVE
     * vertical-entitlement GUC policies (`<prefix>.read_verticals` / `<prefix>.write_verticals`).
     *
     * Strictly product-neutral (S17): callers pass explicit `$runtimeRole`, `$gucPrefix`, and `$scopeGucNoun`.
     *
     * @return list<string>
     */
    #[\NoDiscard]
    public function applyVerticalPolicies(
        string $schema,
        string $table,
        string $verticalSlug,
        string $runtimeRole = 'tenant_runtime',
        string $gucPrefix = 'tenant',
        string $scopeGucNoun = 'scope',
        string $accountColumn = 'account_id',
        ?string $accountFunctionCall = null,
        ?string $visibleScopesFunctionCall = null,
        bool $execute = true,
    ): array {
        $validSchema = self::assertIdentifier($schema, 'schema');
        $validTable = self::assertIdentifier($table, 'table');
        $validSlug = self::assertIdentifier($verticalSlug, 'verticalSlug');
        $validRole = self::assertNonPrivilegedRole($runtimeRole, 'runtimeRole');
        $validPrefix = self::assertIdentifier($gucPrefix, 'gucPrefix');
        $validScopeNoun = self::assertIdentifier($scopeGucNoun, 'scopeGucNoun');
        $validAccountCol = self::assertIdentifier($accountColumn, 'accountColumn');
        $validScopeCol = self::assertIdentifier($validScopeNoun.'_id', 'scopeColumn');

        self::assertPolicyPrefixLength('p_'.$validTable);
        self::assertPolicyPrefixLength('r_'.$validTable);

        $accountExpr = $accountFunctionCall !== null
            ? sprintf('(SELECT %s)', self::assertFunctionCall($accountFunctionCall))
            : self::gucUuidExpr($validPrefix.'.account_id');

        $visibleScopesExpr = $visibleScopesFunctionCall !== null
            ? sprintf('(SELECT %s)::uuid[]', self::assertFunctionCall($visibleScopesFunctionCall))
            : self::gucUuidArrayExpr($validPrefix.'.visible_'.$validScopeNoun.'_ids');

        $activeScopeExpr = self::gucUuidFallbackExpr(
            $validPrefix.'.active_'.$validScopeNoun.'_id',
            $validPrefix.'.'.$validScopeNoun.'_id',
        );

        $readVerticalsGuc = self::assertGucName($validPrefix.'.read_verticals');
        $writeVerticalsGuc = self::assertGucName($validPrefix.'.write_verticals');

        $qualifiedTable = sprintf('"%s"."%s"', $validSchema, $validTable);
        $quotedAccountCol = sprintf('"%s"', $validAccountCol);
        $quotedScopeCol = sprintf('"%s"', $validScopeCol);

        $orgReadPred = sprintf(
            '(%s = %s AND (%s = %s OR %s = ANY(%s)))',
            $quotedAccountCol,
            $accountExpr,
            $quotedScopeCol,
            $activeScopeExpr,
            $quotedScopeCol,
            $visibleScopesExpr,
        );
        $orgWriteCheckPred = sprintf(
            '(%s = %s AND %s = %s)',
            $quotedAccountCol,
            $accountExpr,
            $quotedScopeCol,
            $activeScopeExpr,
        );

        // The comparison stays inside the scalar subquery. ANY((SELECT text[])) is a
        // subquery of an array, and PostgreSQL then casts the slug to text[] and
        // rejects CREATE POLICY with "malformed array literal".
        $verticalMembership = static fn (string $slug, string $guc): string => sprintf(
            "(SELECT '%s' = ANY(pg_catalog.string_to_array(COALESCE(pg_catalog.current_setting('%s', true), ''), ',')))",
            $slug,
            $guc,
        );
        $vertReadPred = $verticalMembership($validSlug, $readVerticalsGuc);
        $vertWritePred = $verticalMembership($validSlug, $writeVerticalsGuc);

        $pSel = self::assertIdentifier('p_'.$validTable.'_org_sel', 'permissiveSelectPolicy');
        $pIns = self::assertIdentifier('p_'.$validTable.'_org_ins', 'permissiveInsertPolicy');
        $pUpd = self::assertIdentifier('p_'.$validTable.'_org_upd', 'permissiveUpdatePolicy');
        $pDel = self::assertIdentifier('p_'.$validTable.'_org_del', 'permissiveDeletePolicy');

        $rSel = self::assertIdentifier('r_'.$validTable.'_vert_sel', 'restrictiveSelectPolicy');
        $rIns = self::assertIdentifier('r_'.$validTable.'_vert_ins', 'restrictiveInsertPolicy');
        $rUpd = self::assertIdentifier('r_'.$validTable.'_vert_upd', 'restrictiveUpdatePolicy');
        $rDel = self::assertIdentifier('r_'.$validTable.'_vert_del', 'restrictiveDeletePolicy');

        $statements = [
            sprintf('ALTER TABLE %s ENABLE ROW LEVEL SECURITY;', $qualifiedTable),
            sprintf('ALTER TABLE %s FORCE ROW LEVEL SECURITY;', $qualifiedTable),
            sprintf('REVOKE ALL ON TABLE %s FROM PUBLIC;', $qualifiedTable),
            sprintf('GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE %s TO "%s";', $qualifiedTable, $validRole),
            sprintf('CREATE POLICY "%s" ON %s AS PERMISSIVE FOR SELECT TO "%s" USING (%s);', $pSel, $qualifiedTable, $validRole, $orgReadPred),
            sprintf('CREATE POLICY "%s" ON %s AS PERMISSIVE FOR INSERT TO "%s" WITH CHECK (%s);', $pIns, $qualifiedTable, $validRole, $orgWriteCheckPred),
            sprintf('CREATE POLICY "%s" ON %s AS PERMISSIVE FOR UPDATE TO "%s" USING (%s) WITH CHECK (%s);', $pUpd, $qualifiedTable, $validRole, $orgReadPred, $orgWriteCheckPred),
            sprintf('CREATE POLICY "%s" ON %s AS PERMISSIVE FOR DELETE TO "%s" USING (%s);', $pDel, $qualifiedTable, $validRole, $orgReadPred),
            sprintf('CREATE POLICY "%s" ON %s AS RESTRICTIVE FOR SELECT TO "%s" USING (%s);', $rSel, $qualifiedTable, $validRole, $vertReadPred),
            sprintf('CREATE POLICY "%s" ON %s AS RESTRICTIVE FOR INSERT TO "%s" WITH CHECK (%s);', $rIns, $qualifiedTable, $validRole, $vertWritePred),
            sprintf('CREATE POLICY "%s" ON %s AS RESTRICTIVE FOR UPDATE TO "%s" USING (%s) WITH CHECK (%s);', $rUpd, $qualifiedTable, $validRole, $vertWritePred, $vertWritePred),
            sprintf('CREATE POLICY "%s" ON %s AS RESTRICTIVE FOR DELETE TO "%s" USING (%s);', $rDel, $qualifiedTable, $validRole, $vertWritePred),
        ];

        if ($execute) {
            $this->apply($statements);
        }

        return $statements;
    }

    private function denyPredicate(): string
    {
        if ($this->denyGuardGuc !== null) {
            return sprintf('false AND %s IS NOT NULL', self::gucUuidExpr($this->denyGuardGuc));
        }

        return 'false';
    }

    private function withCombinedPredicates(
        ?string $select,
        ?string $insert,
        ?string $updateUsing,
        ?string $updateCheck,
        ?string $delete,
    ): self {
        return $this->withState(
            selectPredicate: self::andExpr($this->selectPredicate, $select),
            insertPredicate: self::andExpr($this->insertPredicate, $insert),
            updateUsingPredicate: self::andExpr($this->updateUsingPredicate, $updateUsing),
            updateCheckPredicate: self::andExpr($this->updateCheckPredicate, $updateCheck),
            deletePredicate: self::andExpr($this->deletePredicate, $delete),
        );
    }

    /**
     * @param  list<string>|null  $runtimeRoles
     * @param  list<string>|null  $writerRoles
     */
    private function withState(
        ?array $runtimeRoles = null,
        ?array $writerRoles = null,
        ?string $maintenanceRole = null,
        ?string $selectPredicate = null,
        ?string $insertPredicate = null,
        ?string $updateUsingPredicate = null,
        ?string $updateCheckPredicate = null,
        ?string $deletePredicate = null,
        ?bool $isWormOrRo = null,
        ?bool $isAppendOnlyWorm = null,
        ?bool $isReadOnlyForRuntime = null,
        ?bool $allowDelete = null,
        ?bool $isLeafPartition = null,
        ?string $denyGuardGuc = null,
    ): self {
        return new self(
            db: $this->db,
            schema: $this->schema,
            table: $this->table,
            policyPrefix: $this->policyPrefix,
            runtimeRoles: $runtimeRoles ?? $this->runtimeRoles,
            writerRoles: $writerRoles ?? $this->writerRoles,
            maintenanceRole: $maintenanceRole ?? $this->maintenanceRole,
            selectPredicate: $selectPredicate ?? $this->selectPredicate,
            insertPredicate: $insertPredicate ?? $this->insertPredicate,
            updateUsingPredicate: $updateUsingPredicate ?? $this->updateUsingPredicate,
            updateCheckPredicate: $updateCheckPredicate ?? $this->updateCheckPredicate,
            deletePredicate: $deletePredicate ?? $this->deletePredicate,
            isWormOrRo: $isWormOrRo ?? $this->isWormOrRo,
            isAppendOnlyWorm: $isAppendOnlyWorm ?? $this->isAppendOnlyWorm,
            isReadOnlyForRuntime: $isReadOnlyForRuntime ?? $this->isReadOnlyForRuntime,
            allowDelete: $allowDelete ?? $this->allowDelete,
            isLeafPartition: $isLeafPartition ?? $this->isLeafPartition,
            denyGuardGuc: $denyGuardGuc ?? $this->denyGuardGuc,
        );
    }

    private static function andExpr(?string $existing, ?string $added): ?string
    {
        if ($added === null) {
            return $existing;
        }
        if ($existing === null) {
            return $added;
        }

        return sprintf('(%s AND %s)', $existing, $added);
    }

    /**
     * @param  list<string>  $roles
     */
    private static function formatRoleList(array $roles): string
    {
        return implode(', ', array_map(
            static fn (string $role): string => sprintf('"%s"', $role),
            $roles,
        ));
    }

    private static function assertPolicyPrefixLength(string $prefix): void
    {
        if (strlen($prefix) > self::MAX_POLICY_PREFIX_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'Policy prefix "%s" exceeds maximum length of %d bytes.',
                $prefix,
                self::MAX_POLICY_PREFIX_LENGTH,
            ));
        }
    }

    private static function assertNonPrivilegedRole(string $role, string $label): string
    {
        $valid = self::assertIdentifier($role, $label);
        if ($valid === 'public'
            || str_ends_with($valid, '_owner')
            || str_ends_with($valid, '_migrator')
            || str_ends_with($valid, '_maintenance')) {
            throw new InvalidArgumentException(sprintf(
                'Role "%s" is not permitted as a non-privileged %s.',
                $valid,
                $label,
            ));
        }

        return $valid;
    }

    private static function assertIdentifier(string $identifier, string $label): string
    {
        if (preg_match(self::IDENT_PATTERN, $identifier) !== 1) {
            throw new InvalidArgumentException(sprintf('Unsafe SQL identifier for %s: "%s".', $label, $identifier));
        }

        return $identifier;
    }

    private static function assertGucName(string $gucName): string
    {
        if (preg_match(self::GUC_PATTERN, $gucName) !== 1) {
            throw new InvalidArgumentException(sprintf('Unsafe PostgreSQL GUC name: "%s".', $gucName));
        }

        return $gucName;
    }

    private static function assertFunctionCall(string $functionCall): string
    {
        if (preg_match(self::FN_CALL_PATTERN, $functionCall) !== 1) {
            throw new InvalidArgumentException(sprintf('Unsafe SQL visibility function call: "%s".', $functionCall));
        }

        return $functionCall;
    }
}
