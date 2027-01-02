<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use Flex\Foundation\Context\Laravel\DatabaseScopeControl;
use Flex\Setup\Data\DeploymentOptions;
use Flex\System\Recovery\Console\ReconcileRecoveryCommand;
use Flex\System\Recovery\Console\VerifyRecoveryCommand;
use Flex\System\Recovery\ReconcileRecovery;
use Flex\System\Recovery\RestrictionJournal;
use Flex\System\Recovery\VerifyRestoredSet;
use Flex\System\Release\Console\ReconcileReleaseCommand;
use Flex\System\Release\ReconcileRelease;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Tests\Acceptance\Recovery\RecoveryTestHarness;

require_once __DIR__.'/../../Acceptance/Recovery/RecoveryTestHarness.php';

final class RecoveryAndReleaseCliTest extends RecoveryTestHarness
{
    public function test_verify_recovery_command_succeeds_and_rejects_same_cluster(): void
    {
        $appConn = DB::connection('pgsql');
        $ctrlConn = DB::connection('control');
        $appSys = $this->clusterIdentity($appConn);
        $ctrlSys = $this->clusterIdentity($ctrlConn);
        $release = $this->createSignedRelease('b0', 1, [1, 2], [1, 2], profile: 'store');
        $lsn = $this->currentLsn($appConn);

        $trustFile = $this->workDir.'/trust-roots.json';
        $intentFile = $this->workDir.'/verify-intent.json';
        $evidenceFile = $this->workDir.'/verify-evidence.json';
        $badEvidenceFile = $this->workDir.'/verify-bad-evidence.json';

        file_put_contents($trustFile, json_encode($this->trustRoots()->toArray(), JSON_THROW_ON_ERROR));
        file_put_contents($intentFile, json_encode([
            'operationId' => 'cli-verify-01',
            'installationId' => self::INSTALL_ID,
            'accountId' => self::ACCOUNT_ID,
            'product' => 'flexcms',
            'profile' => 'store',
            'backupId' => 'backup-01',
            'releaseId' => 'b0',
            'manifestPath' => $release['manifestPath'],
            'baseManifestPath' => null,
            'releaseTreeDir' => $release['treeDir'],
            'expectedSchemaPlanDigest' => $release['schemaPlanDigest'],
            'expectedEntitlementSequence' => 0,
            'startLsn' => $lsn,
            'secondOrderCommitLsn' => $lsn,
            'targetLsn' => $lsn,
            'archivedThroughLsn' => $lsn,
            'expectedTimeline' => 1,
            'objectStoreRoot' => $this->workDir.'/objects',
            'expectedObjects' => [],
            'platform' => $this->platform,
            'now' => '2026-12-30T00:00:00Z',
            'reservationFile' => $this->workDir.'/reservation.json',
        ], JSON_THROW_ON_ERROR));
        file_put_contents($evidenceFile, json_encode([
            'actualRestoredLsn' => $lsn,
            'actualTimeline' => 1,
            'walContinuous' => true,
            'appClusterSystemId' => $appSys['id'],
            'controlClusterSystemId' => $ctrlSys['id'],
            'actualSchemaPlanDigest' => $release['schemaPlanDigest'],
            'actualEntitlementSequence' => 0,
            'restoredRestrictionPosition' => 0,
            'restoredRestrictionDigest' => hash('sha256', 'base'),
            'restoreEpochBefore' => self::EPOCH_1,
        ], JSON_THROW_ON_ERROR));
        file_put_contents($badEvidenceFile, json_encode([
            'actualRestoredLsn' => $lsn,
            'actualTimeline' => 1,
            'walContinuous' => true,
            'appClusterSystemId' => $appSys['id'],
            'controlClusterSystemId' => $appSys['id'],
            'actualSchemaPlanDigest' => $release['schemaPlanDigest'],
            'actualEntitlementSequence' => 0,
            'restoredRestrictionPosition' => 0,
            'restoredRestrictionDigest' => hash('sha256', 'base'),
            'restoreEpochBefore' => self::EPOCH_1,
        ], JSON_THROW_ON_ERROR));

        $this->bindCliDefaults();
        [$okExit, $okRaw] = $this->runCommand(new VerifyRecoveryCommand, [
            '--intent' => $intentFile,
            '--evidence' => $evidenceFile,
            '--trust-roots' => $trustFile,
            '--json' => true,
        ]);
        $okOut = json_decode($okRaw, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(Command::SUCCESS, $okExit, $okRaw);
        self::assertTrue($okOut['valid']);
        self::assertSame('CONTINUE_RECONCILIATION', $okOut['decision']);
        self::assertTrue($okOut['controlIndependent']);

        [$failExit, $failRaw] = $this->runCommand(new VerifyRecoveryCommand, [
            '--intent' => $intentFile,
            '--evidence' => $badEvidenceFile,
            '--trust-roots' => $trustFile,
            '--json' => true,
        ]);
        $failOut = json_decode($failRaw, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(Command::FAILURE, $failExit);
        self::assertFalse($failOut['valid']);
        self::assertSame('control_not_independent', $failOut['reasonCode']);
        self::assertSame('BLOCKED', $failOut['decision']);
    }

    public function test_reconcile_recovery_command_always_keeps_traffic_closed(): void
    {
        $appConn = DB::connection('pgsql');
        $ctrlConn = DB::connection('control');
        $appSys = $this->clusterIdentity($appConn);
        $ctrlSys = $this->clusterIdentity($ctrlConn);
        $release = $this->createSignedRelease('b0', 1, [1, 2], [1, 2], profile: 'store');

        $journalDir = $this->workDir.'/journal';
        $keyFile = $this->workDir.'/journal.key';
        $hmacKey = random_bytes(32);
        file_put_contents($keyFile, bin2hex($hmacKey));
        $journal = new RestrictionJournal($journalDir, $hmacKey);
        $baseCp = $journal->seedBase(self::INSTALL_ID, self::EPOCH_1, 1, hash('sha256', 'cli-base-cp'));
        $appConn->table('sys_installations')->where('installation_id', self::INSTALL_ID)->update([
            'restriction_position' => $baseCp->position,
            'restriction_digest' => $baseCp->digest,
        ]);

        $lsn = $this->currentLsn($appConn);
        self::assertSame(0, VerifyRestoredSet::compareLsn($lsn, $lsn));

        $trustFile = $this->workDir.'/trust-roots.json';
        $intentFile = $this->workDir.'/reconcile-intent.json';
        $evidenceFile = $this->workDir.'/reconcile-evidence.json';
        file_put_contents($trustFile, json_encode($this->trustRoots()->toArray(), JSON_THROW_ON_ERROR));
        file_put_contents($intentFile, json_encode([
            'operationId' => 'cli-reconcile-01',
            'installationId' => self::INSTALL_ID,
            'accountId' => self::ACCOUNT_ID,
            'product' => 'flexcms',
            'profile' => 'store',
            'backupId' => 'backup-01',
            'releaseId' => 'b0',
            'manifestPath' => $release['manifestPath'],
            'baseManifestPath' => null,
            'releaseTreeDir' => $release['treeDir'],
            'expectedSchemaPlanDigest' => $release['schemaPlanDigest'],
            'expectedEntitlementSequence' => 0,
            'startLsn' => $lsn,
            'secondOrderCommitLsn' => $lsn,
            'targetLsn' => $lsn,
            'archivedThroughLsn' => $lsn,
            'expectedTimeline' => 1,
            'objectStoreRoot' => $this->workDir.'/objects',
            'expectedObjects' => [],
            'platform' => $this->platform,
            'now' => '2026-12-30T00:00:00Z',
            'reservationFile' => $this->workDir.'/state/epoch-reservation.json',
        ], JSON_THROW_ON_ERROR));
        file_put_contents($evidenceFile, json_encode([
            'actualRestoredLsn' => $lsn,
            'actualTimeline' => 1,
            'walContinuous' => true,
            'appClusterSystemId' => $appSys['id'],
            'controlClusterSystemId' => $ctrlSys['id'],
            'actualSchemaPlanDigest' => $release['schemaPlanDigest'],
            'actualEntitlementSequence' => 0,
            'restoredRestrictionPosition' => $baseCp->position,
            'restoredRestrictionDigest' => $baseCp->digest,
            'restoreEpochBefore' => self::EPOCH_1,
        ], JSON_THROW_ON_ERROR));

        $this->bindCliDefaults();
        [$exit, $raw] = $this->runCommand(new ReconcileRecoveryCommand, [
            '--intent' => $intentFile,
            '--evidence' => $evidenceFile,
            '--journal-dir' => $journalDir,
            '--journal-key-file' => $keyFile,
            '--expected-control-revision' => '1',
            '--app-connection' => 'pgsql',
            '--control-connection' => 'control',
            '--trust-roots' => $trustFile,
            '--json' => true,
        ]);
        $out = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        // Without an external receiver verifier, VerifyOutcomes fails closed with store_verifier_missing
        // after completing close -> drain -> epoch rotation -> replay -> reopen, keeping traffic closed.
        self::assertSame(Command::FAILURE, $exit, $raw);
        self::assertSame('BLOCKED', $out['decision']);
        self::assertFalse($out['trafficAllowed']);
        self::assertSame('store_verifier_missing', $out['reasonCode']);
        self::assertNotSame(self::EPOCH_1, $out['restoreEpoch']);
        self::assertCount(3, $out['controlTransitions']);

        [$badExit, $badRaw] = $this->runCommand(new ReconcileRecoveryCommand, [
            '--intent' => $this->workDir.'/missing.json',
            '--evidence' => $evidenceFile,
            '--journal-dir' => $journalDir,
            '--journal-key-file' => $keyFile,
            '--expected-control-revision' => '1',
            '--json' => true,
        ]);
        $badOut = json_decode($badRaw, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(Command::FAILURE, $badExit);
        self::assertFalse($badOut['trafficAllowed']);
        self::assertSame('BLOCKED', $badOut['decision']);
    }

    public function test_reconcile_release_command_switches_pointer_and_rejects_incompatible(): void
    {
        $b0 = $this->createSignedRelease('b0', 1, [1, 2], [1, 2], '<?php return "n";');
        $b1 = $this->createSignedRelease('b1', 2, [1, 2], [1, 2], '<?php return "n+1";');
        $currentLink = $this->workDir.'/current';
        symlink($b0['treeDir'], $currentLink);

        $trustFile = $this->workDir.'/trust-roots.json';
        $intentFile = $this->workDir.'/release-intent.json';
        file_put_contents($trustFile, json_encode($this->trustRoots()->toArray(), JSON_THROW_ON_ERROR));
        file_put_contents($intentFile, json_encode([
            'installationId' => self::INSTALL_ID,
            'operationId' => 'cli-release-01',
            'product' => 'flexcms',
            'profile' => 'cms',
            'previousReleaseId' => 'b0',
            'previousManifestPath' => $b0['manifestPath'],
            'previousBaseManifestPath' => null,
            'previousTreeDir' => $b0['treeDir'],
            'targetReleaseId' => 'b1',
            'targetManifestPath' => $b1['manifestPath'],
            'targetBaseManifestPath' => null,
            'targetTreeDir' => $b1['treeDir'],
            'schemaPlanDigest' => $b1['schemaPlanDigest'],
            'targetSchemaVersion' => 2,
            'currentLink' => $currentLink,
            'lockDir' => $this->workDir.'/state/lock',
            'journalDir' => $this->workDir.'/state/journal',
            'barrierFile' => $this->workDir.'/state/write-barrier.json',
            'fallbackDir' => $this->workDir.'/state/fallback',
            'platform' => $this->platform,
            'now' => '2026-12-30T00:00:00Z',
        ], JSON_THROW_ON_ERROR));

        $this->bindCliDefaults();
        [$failExit, $failRaw] = $this->runCommand(new ReconcileReleaseCommand, [
            '--intent' => $intentFile,
            '--trust-roots' => $trustFile,
            '--domain-check' => ['read_n_minus_1=false'],
            '--skip-schema' => true,
            '--json' => true,
        ]);
        $failOut = json_decode($failRaw, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(Command::FAILURE, $failExit);
        self::assertSame('blocked_incompatible', $failOut['status']);
        self::assertSame(realpath($b0['treeDir']), realpath($currentLink));

        [$okExit, $okRaw] = $this->runCommand(new ReconcileReleaseCommand, [
            '--intent' => $intentFile,
            '--trust-roots' => $trustFile,
            '--active-workers' => '0',
            '--skip-schema' => true,
            '--json' => true,
        ]);
        $okOut = json_decode($okRaw, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(Command::SUCCESS, $okExit, $okRaw);
        self::assertSame('ready', $okOut['status']);
        self::assertSame('b1', $okOut['activeReleaseId']);
        self::assertSame(realpath($b1['treeDir']), realpath($currentLink));
    }

    private function bindCliDefaults(): void
    {
        $app = $this->appInstance;
        self::assertNotNull($app);
        $app->instance(DeploymentOptions::class, new DeploymentOptions(
            trustRootsPath: $this->workDir.'/trust-roots.json',
        ));
        $app->instance(VerifyRestoredSet::class, new VerifyRestoredSet);
        $app->instance(ReconcileRecovery::class, new ReconcileRecovery);
        $app->instance(ReconcileRelease::class, new ReconcileRelease);
        $app->instance(DatabaseScopeControl::class, $this->scopeControl());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{int, string}
     */
    private function runCommand(Command $command, array $input): array
    {
        $app = $this->appInstance;
        self::assertNotNull($app);
        $console = new ConsoleApplication;
        foreach (['config:clear', 'route:clear', 'view:clear'] as $name) {
            $sub = new class($name) extends Command
            {
                public function __construct(string $name)
                {
                    parent::__construct();
                    $this->setName($name);
                }

                public function handle(): int
                {
                    return self::SUCCESS;
                }
            };
            $sub->setLaravel($app);
            $console->addCommand($sub);
        }
        $command->setApplication($console);
        $command->setLaravel($app);
        $buffer = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL);
        $exit = $command->run(new ArrayInput($input), $buffer);

        return [$exit, trim($buffer->fetch())];
    }
}
