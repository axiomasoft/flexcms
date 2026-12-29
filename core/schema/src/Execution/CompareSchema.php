<?php

declare(strict_types=1);

namespace CoreX\Schema\Execution;

use CoreX\Schema\Data\SchemaCatalogSnapshot;
use CoreX\Schema\Data\SchemaDiff;
use CoreX\Schema\Data\SchemaPlan;
use CoreX\Schema\Exceptions\SchemaSplitConnectionException;
use CoreX\Schema\Introspection\CatalogSnapshotDiffer;
use CoreX\Schema\Introspection\PgCatalogIntrospector;
use Illuminate\Database\DatabaseManager;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Enums\SchemaScope;
use PDO;

/**
 * Read-only PostgreSQL 17 catalog & migration journal inspector and comparator.
 * Never mutates database state. Uses positional comparison where order matters (e.g., attnum).
 */
final readonly class CompareSchema
{
    private PgCatalogIntrospector $introspector;

    private CatalogSnapshotDiffer $differ;

    public function __construct(
        private DatabaseManager $db,
        private SchemaMigrator $migrator,
    ) {
        $this->introspector = new PgCatalogIntrospector($this->db);
        $this->differ = new CatalogSnapshotDiffer;
    }

    /**
     * Verifies actual PostgreSQL current_database() and current_schema() match the SchemaPlan target.
     * Shared by both CompareSchema and ApplySchema.
     *
     * @return array{database: string, schema: string, role: string, pid: int}
     *
     * @throws SchemaSplitConnectionException
     */
    public function assertTargetIdentity(SchemaPlan $plan, ?string $connectionName = null): array
    {
        return $this->introspector->assertTargetIdentity($plan, $connectionName);
    }

    public function handle(SchemaPlan $plan, bool $useFreshConnection = false): SchemaDiff
    {
        $activeConnection = $plan->connection;
        $clonedConnection = null;

        if ($useFreshConnection) {
            $cloneConfig = $this->introspector->resolveFreshConnectionConfig($plan->connection);
            $cloneName = '__flexcms_verify_'.bin2hex(random_bytes(8));
            $cloneConfig['name'] = $cloneName;
            $existingOptions = is_array($cloneConfig['options'] ?? null) ? $cloneConfig['options'] : [];
            $existingOptions[PDO::ATTR_PERSISTENT] = false;
            $cloneConfig['options'] = $existingOptions;

            $this->db->connectUsing($cloneName, $cloneConfig, true);
            $activeConnection = $cloneName;
            $clonedConnection = $cloneName;
        }

        try {
            $this->assertTargetIdentity($plan, $activeConnection);

            $snapshot = $this->captureSnapshot($activeConnection, $plan->schemaName, $plan->connection);
            $plannedMigrations = $plan->migrationNames();
            $applied = $snapshot->appliedMigrationNames();

            $plannedLookup = array_fill_keys($plannedMigrations, true);
            $appliedLookup = array_fill_keys($applied, true);

            $journalApplied = [];
            $journalPending = [];
            foreach ($plannedMigrations as $m) {
                if (isset($appliedLookup[$m])) {
                    $journalApplied[] = $m;
                } else {
                    $journalPending[] = $m;
                }
            }

            $journalUnknown = [];
            foreach ($applied as $m) {
                if (! isset($plannedLookup[$m])) {
                    $journalUnknown[] = $m;
                }
            }

            $scopes = array_values(array_unique(array_map(static fn (array $g): string => $g['scope'], $plan->groups)));
            foreach ($scopes as $scopeValue) {
                $scope = SchemaScope::from($scopeValue);
                $connArg = $scope === SchemaScope::Dedicated ? null : $activeConnection;
                foreach ($this->migrator->status($scope, $connArg) as $status) {
                    foreach ($status->unknown as $u) {
                        if (! in_array($u, $journalUnknown, true)) {
                            $journalUnknown[] = $u;
                        }
                    }
                }
            }
            sort($journalUnknown, SORT_STRING);

            $missing = [];
            $extra = [];
            $changed = [];
            $ownerMismatch = [];
            $expectedDigest = $plan->expectedCatalog?->catalogDigest;

            foreach ($snapshot->indexes as $table => $idxs) {
                foreach ($idxs as $idxName => $meta) {
                    if (($meta['indisvalid'] ?? true) !== true || ($meta['indisready'] ?? true) !== true) {
                        $changed[] = [
                            'kind' => 'index_invalid',
                            'table' => $table,
                            'name' => $idxName,
                            'setId' => $plan->tableOwners[$table] ?? null,
                            'indisvalid' => $meta['indisvalid'] ?? false,
                            'indisready' => $meta['indisready'] ?? false,
                        ];
                    }
                }
            }

            $state = $this->differ->evaluateAndClassifyState(
                snapshot: $snapshot,
                plan: $plan,
                plannedMigrations: $plannedMigrations,
                journalApplied: $journalApplied,
                journalPending: $journalPending,
                journalUnknown: $journalUnknown,
                missing: $missing,
                extra: $extra,
                changed: $changed,
                ownerMismatch: $ownerMismatch,
            );

            $firstDifference = $this->differ->pickFirstDifference($missing, $extra, $changed, $ownerMismatch);

            $matches = $state === SchemaDiff::STATE_APPLIED_CLEAN
                && $expectedDigest !== null
                && hash_equals($expectedDigest, $snapshot->catalogDigest)
                && $missing === []
                && $extra === []
                && $changed === []
                && $ownerMismatch === []
                && $journalPending === []
                && $journalUnknown === []
                && $snapshot->journalDuplicates === [];

            return new SchemaDiff(
                matches: $matches,
                state: $state,
                connection: $plan->connection,
                database: $snapshot->database,
                schema: $snapshot->schema,
                actualDigest: $snapshot->catalogDigest,
                expectedDigest: $expectedDigest,
                missing: $missing,
                extra: $extra,
                changed: $changed,
                ownerMismatch: $ownerMismatch,
                journalApplied: $journalApplied,
                journalPending: $journalPending,
                journalUnknown: $journalUnknown,
                journalDuplicates: $snapshot->journalDuplicates,
                firstDifference: $firstDifference,
                snapshot: $snapshot,
            );
        } finally {
            if ($clonedConnection !== null) {
                $this->db->purge($clonedConnection);
            }
        }
    }

    /**
     * N02 comparison: compares actual database catalog against an independently replayed clean database.
     */
    public function compareSnapshots(
        SchemaCatalogSnapshot $actual,
        SchemaCatalogSnapshot $expected,
        SchemaPlan $plan,
    ): SchemaDiff {
        $missing = [];
        $extra = [];
        $changed = [];
        $ownerMismatch = [];

        $this->differ->diffCatalogs(
            actual: $actual,
            expected: $expected,
            tableOwners: $plan->tableOwners,
            missing: $missing,
            extra: $extra,
            changed: $changed,
            ownerMismatch: $ownerMismatch,
        );

        $planned = $plan->migrationNames();
        $applied = $actual->appliedMigrationNames();
        $appliedLookup = array_fill_keys($applied, true);
        $plannedLookup = array_fill_keys($planned, true);

        $journalApplied = array_values(array_filter($planned, static fn (string $m): bool => isset($appliedLookup[$m])));
        $journalPending = array_values(array_filter($planned, static fn (string $m): bool => ! isset($appliedLookup[$m])));
        $journalUnknown = array_values(array_filter($applied, static fn (string $m): bool => ! isset($plannedLookup[$m])));
        sort($journalUnknown, SORT_STRING);

        $firstDifference = $this->differ->pickFirstDifference($missing, $extra, $changed, $ownerMismatch);
        $clean = hash_equals($expected->catalogDigest, $actual->catalogDigest)
            && $missing === []
            && $extra === []
            && $changed === []
            && $ownerMismatch === []
            && $journalPending === []
            && $journalUnknown === []
            && $actual->journalDuplicates === [];

        return new SchemaDiff(
            matches: $clean,
            state: $clean ? SchemaDiff::STATE_APPLIED_CLEAN : SchemaDiff::STATE_STRUCTURE_MISMATCH,
            connection: $actual->connection,
            database: $actual->database,
            schema: $actual->schema,
            actualDigest: $actual->catalogDigest,
            expectedDigest: $expected->catalogDigest,
            missing: $missing,
            extra: $extra,
            changed: $changed,
            ownerMismatch: $ownerMismatch,
            journalApplied: $journalApplied,
            journalPending: $journalPending,
            journalUnknown: $journalUnknown,
            journalDuplicates: $actual->journalDuplicates,
            firstDifference: $firstDifference,
            snapshot: $actual,
        );
    }

    /**
     * Captures the full normalized PostgreSQL 17 catalog following plan/examples/migrations/10-catalog.sql.example.
     */
    public function captureSnapshot(string $connection, string $schema = 'public', ?string $reportedConnection = null): SchemaCatalogSnapshot
    {
        return $this->introspector->captureSnapshot($connection, $schema, $reportedConnection);
    }
}
