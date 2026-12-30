<?php

declare(strict_types=1);

namespace FlexCMS\Schema\Execution;

use FlexCMS\Schema\Data\SchemaExecutionHooks;
use FlexCMS\Schema\Data\SchemaPlan;
use FlexCMS\Schema\Data\SchemaReport;
use FlexCMS\Schema\Exceptions\SchemaDriftException;
use FlexCMS\Schema\Exceptions\SchemaLockTimeoutException;
use FlexCMS\Schema\Exceptions\SchemaPlanException;
use FlexCMS\Schema\Exceptions\SchemaSplitConnectionException;
use Illuminate\Database\DatabaseManager;
use Packman\Schema\Contracts\Migration\SchemaMigrator;

/**
 * Applies a validated SchemaPlan on one physical PostgreSQL database under an outer session-level
 * advisory lock (alias-independent, held through post-commit verification) and per-group transactions
 * covering DDL, module ownership claims, and Laravel's migrations journal.
 */
final class ApplySchema
{
    private readonly SchemaLockGuard $lockGuard;

    private readonly SchemaGroupExecutor $groupExecutor;

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly SchemaMigrator $migrator,
        private readonly CompareSchema $compare,
        private readonly ?SchemaExecutionHooks $hooks = null,
    ) {
        $this->lockGuard = new SchemaLockGuard($this->db);
        $this->groupExecutor = new SchemaGroupExecutor(
            $this->db,
            $this->migrator,
            $this->compare,
            $this->lockGuard,
            $this->hooks,
        );
    }

    /**
     * Computes an alias-independent 32-bit PostgreSQL advisory lock key for one physical database + schema.
     */
    public static function advisoryLockKey(string $database, string $schema = 'public'): int
    {
        $hash = crc32("flexcms:schema:{$database}:{$schema}");
        if ($hash > 2_147_483_647) {
            $hash -= 4_294_967_296;
        }

        return $hash;
    }

    /**
     * @throws SchemaPlanException
     * @throws SchemaDriftException
     * @throws SchemaSplitConnectionException
     * @throws SchemaLockTimeoutException
     */
    public function handle(SchemaPlan $plan): SchemaReport
    {
        if ($plan->compatibilityIssues !== []) {
            throw new SchemaPlanException(
                'incompatible_schema_change',
                'Cannot apply SchemaPlan containing unresolved compatibility issues.',
                ['issues' => $plan->compatibilityIssues],
            );
        }

        $this->groupExecutor->assertBaselinesPresent($plan);
        $this->compare->assertTargetIdentity($plan);
        $db = $this->db->connection($plan->connection);

        $appliedAll = [];
        $alreadyAppliedAll = [];
        $groupTraces = [];
        $sqlLog = [];

        $lockKey = self::advisoryLockKey($plan->database, $plan->schemaName);
        $lockMs = max(1, $plan->lockTimeoutMs);
        $stmtMs = max(1, $plan->statementTimeoutMs);

        $outerLockAcquired = false;
        $lockOwnerPid = null;
        $acquired = $this->lockGuard->acquire($db, $plan, $lockKey, $lockMs);
        $outerLockAcquired = true;
        $lockOwnerPid = $acquired['pid'];
        $outerLockWaitMs = $acquired['waitMs'];
        $outerLockAcquiredNs = $acquired['acquiredNs'];

        $completedNormally = false;
        try {
            $this->lockGuard->assertLockSessionIntact($db, $plan, $lockKey, $lockOwnerPid, 'post_acquire');
            $this->compare->assertTargetIdentity($plan);

            foreach ($plan->groups as $groupIndex => $group) {
                $result = $this->groupExecutor->executeGroup(
                    $db,
                    $plan,
                    $group,
                    $groupIndex,
                    $lockKey,
                    $lockOwnerPid,
                    $lockMs,
                    $stmtMs,
                    $outerLockWaitMs,
                    $sqlLog,
                );
                array_push($appliedAll, ...$result['applied']);
                array_push($alreadyAppliedAll, ...$result['alreadyApplied']);
                $groupTraces[] = $result['trace'];
            }

            $this->lockGuard->assertLockSessionIntact($db, $plan, $lockKey, $lockOwnerPid, 'post_commit');
            $postDiff = $this->compare->handle($plan, useFreshConnection: true);
            $postCommitPid = isset($postDiff->snapshot->session['pid']) ? (int) $postDiff->snapshot->session['pid'] : null;
            if ($lockOwnerPid !== null && ($postCommitPid === null || $postCommitPid === $lockOwnerPid)) {
                throw new SchemaSplitConnectionException(
                    'post_commit_same_session',
                    "Post-commit verification did not read from an independent PostgreSQL backend session (lock PID {$lockOwnerPid}, verify PID ".($postCommitPid ?? 'null').').',
                    ['lockOwnerPid' => $lockOwnerPid, 'postCommitPid' => $postCommitPid],
                );
            }
            if (! $postDiff->matches) {
                throw new SchemaDriftException(
                    $postDiff->state,
                    "Post-commit schema verification failed ({$postDiff->state}) on '{$plan->database}'.",
                    ['diff' => $postDiff->toArray()],
                );
            }

            if ($groupTraces !== [] && $outerLockAcquiredNs > 0) {
                $groupTraces[0]['outerLockHoldMs'] = round((hrtime(true) - $outerLockAcquiredNs) / 1_000_000.0, 3);
            }

            $completedNormally = true;

            return new SchemaReport(
                releaseId: $plan->releaseId,
                profile: $plan->profile,
                connection: $plan->connection,
                database: $plan->database,
                planDigest: $plan->planDigest,
                applied: $appliedAll,
                alreadyApplied: $alreadyAppliedAll,
                groupTraces: $groupTraces,
                sqlLog: $sqlLog,
                diff: $postDiff,
            );
        } finally {
            $this->lockGuard->release($db, $plan, $lockKey, $lockOwnerPid, $outerLockAcquired, $completedNormally);
        }
    }
}
