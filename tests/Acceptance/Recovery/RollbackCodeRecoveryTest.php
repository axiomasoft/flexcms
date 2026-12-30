<?php

declare(strict_types=1);

namespace Tests\Acceptance\Recovery;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\System\Release\CurrentPointer;
use FlexCMS\System\Release\Data\PointerState;
use FlexCMS\System\Release\Data\ReleaseIntent;
use FlexCMS\System\Release\ReconcileRelease;
use FlexCMS\System\Release\WriteBarrier;
use FlexCMS\Trust\Verify\Data\SequenceDecision;
use FlexCMS\Trust\Verify\Data\SequenceFloor;
use FlexCMS\Trust\Verify\SequenceGuard;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/RecoveryTestHarness.php';

/**
 * J8-A: Code rollback on the same DB after readiness failure on release N+1.
 * Guarantees: Order #2 survives, restore_epoch unchanged, SequenceGuard floor
 * never lowered, control route untouched, write pause window <= 120s.
 */
final class RollbackCodeRecoveryTest extends RecoveryTestHarness
{
    public function test_j8a_code_rollback_keeps_order_epoch_and_sequence_floor(): void
    {
        // Place Order #2 on schema N (release b0)
        $order2 = $this->placeOrder('j8a-order-2', 'guest-j8a-2');

        // Seed monotonic SequenceGuard floor at seq=7 on trs_sequences
        DB::table('trs_sequences')->insert([
            'installation_id' => self::INSTALL_ID,
            'stream' => 'entitlement',
            'issuer' => 'flexcms',
            'floor_sequence' => 7,
            'last_digest' => str_repeat('a', 64),
            'updated_at' => '2026-12-30T00:00:00+00:00',
        ]);

        // Create signed compatible release pair (b0 = N, b1 = N+1)
        $b0 = $this->createSignedRelease('b0', 1, [1, 2], [1, 2], '<?php return "n";');
        $b1 = $this->createSignedRelease('b1', 2, [1, 2], [1, 2], '<?php return "n+1";');

        $currentLink = $this->workDir.'/current';
        symlink($b0['treeDir'], $currentLink);

        $barrierFile = $this->workDir.'/state/write-barrier.json';
        $intent = new ReleaseIntent(
            installationId: self::INSTALL_ID,
            operationId: 'j8a-op-01',
            product: 'flexcms',
            profile: 'store',
            previousReleaseId: 'b0',
            previousManifestPath: $b0['manifestPath'],
            previousBaseManifestPath: null,
            previousTreeDir: $b0['treeDir'],
            targetReleaseId: 'b1',
            targetManifestPath: $b1['manifestPath'],
            targetBaseManifestPath: null,
            targetTreeDir: $b1['treeDir'],
            schemaPlanDigest: $b1['schemaPlanDigest'],
            targetSchemaVersion: 2,
            currentLink: $currentLink,
            lockDir: $this->workDir.'/state/lock',
            journalDir: $this->workDir.'/state/journal',
            barrierFile: $barrierFile,
            fallbackDir: $this->workDir.'/state/fallback',
            trustRoots: $this->trustRoots(),
            platform: $this->platform,
            now: new DateTimeImmutable('2026-12-30T00:00:00Z', new DateTimeZone('UTC')),
        );

        $pauseStarted = microtime(true);
        $reconciler = new ReconcileRelease;
        $reload = static fn (PointerState $p): array => [
            'cachesCleared' => true,
            'processes' => [['pid' => 1001, 'role' => 'fpm', 'releaseId' => $p->releaseId]],
        ];

        // Attempt N -> N+1 with deliberate readiness failure
        $attempt = $reconciler->handle(
            intent: $intent,
            applySchema: static function (): void {},
            reloadProcesses: $reload,
            runProbes: static fn (): array => ['http_ready' => false],
            countActiveTx: static fn (): int => 0,
            countActiveWorkers: static fn (): int => 0,
        );
        self::assertSame('readiness_failed', $attempt->status);
        self::assertNotNull($attempt->fallback);
        self::assertTrue((new WriteBarrier)->isPaused($barrierFile), 'Write barrier must remain closed on readiness failure.');

        // Roll back pointer to N (b0) via EmergencySwitch
        $rollback = $reconciler->rollbackWithEmergencySwitch(
            failedIntent: $intent,
            fallback: $attempt->fallback,
            compat: $attempt->compatibility,
            reloadProcesses: $reload,
            runProbes: static fn (): array => ['http_ready' => true],
            pauseStartedAt: $pauseStarted,
        );

        self::assertSame('rolled_back_ready', $rollback->status);
        self::assertTrue($rollback->rolledBack);
        self::assertSame('b0', $rollback->activeReleaseId);
        self::assertLessThanOrEqual(120.0, $rollback->writePauseSeconds, 'J8-A write pause must be <= 120s.');
        self::assertFalse((new WriteBarrier)->isWriteBlocked($barrierFile), 'Write barrier must be lifted after successful rollback.');
        self::assertSame(realpath($b0['treeDir']), (new CurrentPointer)->inspect($currentLink)->targetPath);

        // Order #2 survives, restore_epoch unchanged, control route untouched
        self::assertSame(1, DB::table('cmz_orders')->where('id', $order2['orderId'])->count());
        self::assertSame(self::EPOCH_1, DB::table('sys_installations')->where('installation_id', self::INSTALL_ID)->value('restore_epoch'));
        self::assertSame(1, $this->scopeControl()->resolve($this->accountRef())->controlRevision);

        // SequenceGuard floor never lowered
        $floorSeq = (int) DB::table('trs_sequences')->where('installation_id', self::INSTALL_ID)->where('stream', 'entitlement')->value('floor_sequence');
        self::assertSame(7, $floorSeq);
        $decision = (new SequenceGuard)->compare(new SequenceFloor('entitlement', $floorSeq, str_repeat('a', 64)), 'entitlement', 6, str_repeat('b', 64));
        self::assertSame(SequenceDecision::STATUS_REGRESSION, $decision->status);
    }
}
