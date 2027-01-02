<?php

declare(strict_types=1);

namespace Flex\System\Release\Console;

use Flex\Setup\Data\DeploymentOptions;
use Flex\System\Internal\OperatorJsonInput;
use Flex\System\Release\Data\CompatibilityReport;
use Flex\System\Release\Data\PointerState;
use Flex\System\Release\Data\ReleaseIntent;
use Flex\System\Release\ReconcileRelease;
use Flex\System\Release\ReleaseException;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use Override;
use Throwable;

final class ReconcileReleaseCommand extends Command
{
    #[Override]
    protected $signature = 'flex:release:reconcile
        {--intent= : Path to release intent JSON file}
        {--trust-roots= : Optional path to trust roots JSON file}
        {--active-workers= : Confirmed active background worker count (integer >= 0)}
        {--domain-check=* : Compatibility check override as name=true|false}
        {--skip-schema : Skip running database migrations during schema step}
        {--json : Emit machine-readable JSON output}';

    #[Override]
    protected $description = 'Execute release compatibility check, write barrier, optional migrations, symlink switch, cache refresh, and readiness probe.';

    public function handle(ReconcileRelease $reconciler, DatabaseManager $db, DeploymentOptions $deployment): int
    {
        try {
            $intentPath = $this->option('intent');
            $trustRootsOpt = $this->option('trust-roots');
            $activeWorkersOpt = $this->option('active-workers');
            if (! is_string($intentPath) || $intentPath === '') {
                throw new InvalidArgumentException('Option --intent is required.');
            }

            $activeWorkersProbe = null;
            if (is_string($activeWorkersOpt) && $activeWorkersOpt !== '') {
                if (preg_match('/\A[0-9]+\z/', $activeWorkersOpt) !== 1) {
                    throw new InvalidArgumentException('Option --active-workers must be a non-negative integer.');
                }
                $workerCount = (int) $activeWorkersOpt;
                $activeWorkersProbe = static fn (): int => $workerCount;
            }

            $domainChecks = $this->parseDomainChecks($this->option('domain-check'));
            $skipSchema = $this->option('skip-schema') === true;

            $trustRoots = OperatorJsonInput::loadTrustRoots(is_string($trustRootsOpt) ? $trustRootsOpt : null, $deployment);
            $intent = OperatorJsonInput::buildReleaseIntent(OperatorJsonInput::readJsonObject($intentPath, 'intent'), $trustRoots);

            $countActiveTx = static function () use ($db): int {
                $row = $db->connection()->selectOne(
                    "SELECT count(*)::int AS cnt FROM pg_stat_activity WHERE datname = current_database() AND pid <> pg_backend_pid() AND state IN ('idle in transaction', 'idle in transaction (aborted)', 'active')",
                );

                return is_object($row) && isset($row->cnt) && is_numeric($row->cnt) ? (int) $row->cnt : -1;
            };

            $report = $reconciler->handle(
                intent: $intent,
                applySchema: function (ReleaseIntent $activeIntent) use ($skipSchema): void {
                    if ($skipSchema) {
                        return;
                    }
                    $exit = $this->callSilent('migrate', ['--force' => true]);
                    if ($exit !== self::SUCCESS) {
                        throw new ReleaseException(
                            'schema',
                            'schema_migration_failed',
                            "Database migration failed for target release '{$activeIntent->targetReleaseId}' (exit={$exit}).",
                        );
                    }
                },
                reloadProcesses: function (PointerState $pointer): array {
                    $cleared = false;
                    if ($this->getApplication() !== null) {
                        $cleared = $this->callSilent('config:clear') === self::SUCCESS
                            && $this->callSilent('route:clear') === self::SUCCESS
                            && $this->callSilent('view:clear') === self::SUCCESS;
                    }

                    $pid = getmypid();

                    return [
                        'cachesCleared' => $cleared,
                        'processes' => [[
                            'pid' => $pid !== false && $pid > 0 ? $pid : 1,
                            'role' => 'cli',
                            'releaseId' => $pointer->releaseId,
                        ]],
                    ];
                },
                runProbes: static fn (PointerState $pointer, CompatibilityReport $compat): array => [
                    'release_tree_exists' => $pointer->exists && is_dir($pointer->targetPath),
                    'compatibility_ok' => $compat->compatible,
                ],
                domainChecks: $domainChecks,
                countActiveTx: $countActiveTx,
                countActiveWorkers: $activeWorkersProbe,
            );
        } catch (Throwable $failure) {
            return $this->emitFailure('invalid_input', $failure->getMessage());
        }

        $ok = $report->status === 'ready';

        if ($this->option('json') === true) {
            $this->line(json_encode([
                'status' => $report->status,
                'operationId' => $report->operationId,
                'activeReleaseId' => $report->activeReleaseId,
                'rolledBack' => $report->rolledBack,
                'reasonCode' => $report->reasonCode,
                'writePauseSeconds' => $report->writePauseSeconds,
                'phases' => $report->phases,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return $ok ? self::SUCCESS : self::FAILURE;
        }

        if ($ok) {
            $this->info("Release reconciled: {$report->activeReleaseId} (status=ready).");

            return self::SUCCESS;
        }

        $this->error("Release reconciliation failed ({$report->status}): {$report->reasonCode}");

        return self::FAILURE;
    }

    /** @return array<string, bool> */
    private function parseDomainChecks(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $checks = [];
        foreach ($raw as $entry) {
            if (! is_string($entry) || ! str_contains($entry, '=')) {
                throw new InvalidArgumentException('Each --domain-check must use name=true|false syntax.');
            }
            [$name, $value] = explode('=', $entry, 2);
            $name = trim($name);
            $value = strtolower(trim($value));
            if ($name === '' || ! in_array($value, ['true', 'false'], true)) {
                throw new InvalidArgumentException("Invalid --domain-check entry '{$entry}'. Expected name=true|false.");
            }
            $checks[$name] = $value === 'true';
        }

        return $checks;
    }

    private function emitFailure(string $reasonCode, string $message): int
    {
        if ($this->option('json') === true) {
            $this->line(json_encode([
                'status' => 'failed',
                'reasonCode' => $reasonCode,
                'error' => $message,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return self::FAILURE;
        }

        $this->error($message);

        return self::FAILURE;
    }
}
