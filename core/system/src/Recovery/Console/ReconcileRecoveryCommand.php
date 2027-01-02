<?php

declare(strict_types=1);

namespace Flex\System\Recovery\Console;

use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Laravel\DatabaseScopeControl;
use Flex\Setup\Data\DeploymentOptions;
use Flex\System\Internal\OperatorJsonInput;
use Flex\System\Recovery\ReconcileRecovery;
use Flex\System\Recovery\RestrictionJournal;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use Override;
use Throwable;

final class ReconcileRecoveryCommand extends Command
{
    #[Override]
    protected $signature = 'flex:recovery:reconcile
        {--intent= : Path to recovery intent JSON file}
        {--evidence= : Path to restore evidence JSON file}
        {--journal-dir= : Path to external restriction journal directory}
        {--journal-key-file= : Path to 32-byte raw or 64-hex HMAC key file}
        {--expected-control-revision= : Expected control route revision}
        {--app-connection= : Restored application DB connection name}
        {--control-connection= : Control store DB connection name}
        {--trust-roots= : Optional path to trust roots JSON file}
        {--new-binding-id= : Optional replacement physical binding ID}
        {--new-account-incarnation= : Optional replacement account incarnation}
        {--explicit-epoch= : Optional explicit 64-hex restore epoch}
        {--account-slug= : Optional account slug (defaults to intent accountId)}
        {--json : Emit machine-readable JSON output}';

    #[Override]
    protected $description = 'Run isolated recovery reconciliation and epoch rotation without opening external traffic.';

    public function handle(
        ReconcileRecovery $reconciler,
        DatabaseManager $db,
        DatabaseScopeControl $control,
        DeploymentOptions $deployment,
    ): int {
        try {
            $intentPath = $this->option('intent');
            $evidencePath = $this->option('evidence');
            $journalDir = $this->option('journal-dir');
            $journalKeyFile = $this->option('journal-key-file');
            $expectedRevOpt = $this->option('expected-control-revision');
            $appConnOpt = $this->option('app-connection');
            $controlConnOpt = $this->option('control-connection');
            $trustRootsOpt = $this->option('trust-roots');
            $newBindingOpt = $this->option('new-binding-id');
            $newIncarnationOpt = $this->option('new-account-incarnation');
            $explicitEpochOpt = $this->option('explicit-epoch');

            if (! is_string($intentPath) || $intentPath === ''
                || ! is_string($evidencePath) || $evidencePath === ''
                || ! is_string($journalDir) || $journalDir === ''
                || ! is_string($journalKeyFile) || $journalKeyFile === ''
                || ! is_string($expectedRevOpt) || preg_match('/\A[0-9]+\z/', $expectedRevOpt) !== 1) {
                throw new InvalidArgumentException('Required options: --intent, --evidence, --journal-dir, --journal-key-file, --expected-control-revision (non-negative integer).');
            }

            $trustRoots = OperatorJsonInput::loadTrustRoots(is_string($trustRootsOpt) ? $trustRootsOpt : null, $deployment);
            $intent = OperatorJsonInput::buildRecoveryIntent(OperatorJsonInput::readJsonObject($intentPath, 'intent'), $trustRoots);
            $evidence = OperatorJsonInput::buildRestoreEvidence(OperatorJsonInput::readJsonObject($evidencePath, 'evidence'));
            $journal = new RestrictionJournal($journalDir, OperatorJsonInput::readJournalKey($journalKeyFile));
            $externalCheckpoint = $journal->checkpoint($intent->installationId);

            $appConnection = $db->connection(is_string($appConnOpt) && $appConnOpt !== '' ? $appConnOpt : null);
            $controlConnection = $db->connection(is_string($controlConnOpt) && $controlConnOpt !== '' ? $controlConnOpt : null);

            $accountSlugOpt = $this->option('account-slug');
            $accountSlug = is_string($accountSlugOpt) && $accountSlugOpt !== '' ? $accountSlugOpt : $intent->accountId;

            $report = $reconciler->handle(
                intent: $intent,
                evidence: $evidence,
                restoredApp: $appConnection,
                control: $control,
                controlConnection: $controlConnection,
                account: new AccountRef($intent->accountId, $accountSlug, 'active', [], []),
                expectedControlRevision: (int) $expectedRevOpt,
                journal: $journal,
                externalCheckpoint: $externalCheckpoint,
                newBindingId: is_string($newBindingOpt) && $newBindingOpt !== '' ? $newBindingOpt : null,
                newAccountIncarnation: is_string($newIncarnationOpt) && $newIncarnationOpt !== '' ? $newIncarnationOpt : null,
                explicitEpoch: is_string($explicitEpochOpt) && $explicitEpochOpt !== '' ? $explicitEpochOpt : null,
            );
        } catch (Throwable $failure) {
            return $this->emitFailure('invalid_input', $failure->getMessage());
        }

        $ok = $report->decision === 'CONTINUE_RECONCILIATION' && ! $report->trafficAllowed;

        if ($this->option('json') === true) {
            $this->line(json_encode([
                'decision' => $report->decision,
                'trafficAllowed' => false,
                'operationId' => $report->operationId,
                'reasonCode' => $report->reasonCode,
                'restoreEpoch' => $report->reservation?->restoreEpoch,
                'rtoSeconds' => $report->rtoSeconds,
                'rpoWalBytes' => $report->rpoWalBytes,
                'controlTransitions' => $report->controlTransitions,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return $ok ? self::SUCCESS : self::FAILURE;
        }

        if ($ok) {
            $this->info("Recovery reconciled (trafficAllowed=false, reason={$report->reasonCode}).");

            return self::SUCCESS;
        }

        $this->error("Recovery reconciliation BLOCKED: {$report->reasonCode}");

        return self::FAILURE;
    }

    private function emitFailure(string $reasonCode, string $message): int
    {
        if ($this->option('json') === true) {
            $this->line(json_encode([
                'decision' => 'BLOCKED',
                'trafficAllowed' => false,
                'reasonCode' => $reasonCode,
                'error' => $message,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return self::FAILURE;
        }

        $this->error($message);

        return self::FAILURE;
    }
}
