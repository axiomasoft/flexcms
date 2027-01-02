<?php

declare(strict_types=1);

namespace Flex\System\Recovery\Console;

use Flex\Setup\Data\DeploymentOptions;
use Flex\System\Internal\OperatorJsonInput;
use Flex\System\Recovery\VerifyRestoredSet;
use Illuminate\Console\Command;
use Override;
use Throwable;

final class VerifyRecoveryCommand extends Command
{
    #[Override]
    protected $signature = 'flex:recovery:verify
        {--intent= : Path to recovery intent JSON file}
        {--evidence= : Path to restore evidence JSON file}
        {--trust-roots= : Optional path to trust roots JSON file}
        {--json : Emit machine-readable JSON output}';

    #[Override]
    protected $description = 'Verify restored PostgreSQL backup, WAL bounds, immutable objects, and signed release tree offline.';

    public function handle(VerifyRestoredSet $verifier, DeploymentOptions $deployment): int
    {
        try {
            $intentPath = $this->option('intent');
            $evidencePath = $this->option('evidence');
            $trustRootsOpt = $this->option('trust-roots');
            if (! is_string($intentPath) || $intentPath === '' || ! is_string($evidencePath) || $evidencePath === '') {
                return $this->emitFailure('invalid_arguments', 'Both --intent and --evidence are required.');
            }

            $trustRoots = OperatorJsonInput::loadTrustRoots(is_string($trustRootsOpt) ? $trustRootsOpt : null, $deployment);
            $intent = OperatorJsonInput::buildRecoveryIntent(OperatorJsonInput::readJsonObject($intentPath, 'intent'), $trustRoots);
            $evidence = OperatorJsonInput::buildRestoreEvidence(OperatorJsonInput::readJsonObject($evidencePath, 'evidence'));
            $checkpoint = $verifier->compare($intent, $evidence);
        } catch (Throwable $failure) {
            return $this->emitFailure('invalid_input', $failure->getMessage());
        }

        $decision = $checkpoint->valid ? 'CONTINUE_RECONCILIATION' : 'BLOCKED';
        if ($this->option('json') === true) {
            $this->line(json_encode([
                'valid' => $checkpoint->valid,
                'decision' => $decision,
                'reasonCode' => $checkpoint->reasonCode,
                'installationId' => $checkpoint->installationId,
                'releaseId' => $checkpoint->releaseId,
                'baseReleaseId' => $checkpoint->baseReleaseId,
                'verifiedObjectsCount' => $checkpoint->verifiedObjectsCount,
                'controlIndependent' => $checkpoint->controlIndependent,
                'seal' => $checkpoint->seal,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return $checkpoint->valid ? self::SUCCESS : self::FAILURE;
        }

        if ($checkpoint->valid) {
            $this->info("Recovery verification OK ({$checkpoint->releaseId}, objects={$checkpoint->verifiedObjectsCount}).");

            return self::SUCCESS;
        }

        $this->error("Recovery verification BLOCKED: {$checkpoint->reasonCode}");

        return self::FAILURE;
    }

    private function emitFailure(string $reasonCode, string $message): int
    {
        if ($this->option('json') === true) {
            $this->line(json_encode([
                'valid' => false,
                'decision' => 'BLOCKED',
                'reasonCode' => $reasonCode,
                'error' => $message,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return self::FAILURE;
        }

        $this->error($message);

        return self::FAILURE;
    }
}
