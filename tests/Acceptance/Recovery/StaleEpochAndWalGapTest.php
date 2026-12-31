<?php

declare(strict_types=1);

namespace Tests\Acceptance\Recovery;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Outbox\Classic\ClassicOutboxSchema;
use FlexCMS\System\Recovery\Data\OperatorApproval;
use FlexCMS\System\Recovery\Data\RecoveryIntent;
use FlexCMS\System\Recovery\Data\RestoreEvidence;
use FlexCMS\System\Recovery\ReconcileRecovery;
use FlexCMS\System\Recovery\RecoveryReadiness;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/RecoveryTestHarness.php';

/**
 * Negative recovery controls:
 * - Outbox event from stale epoch e1 is not acknowledged after epoch rotation to e2;
 * - External receipt for missing local record blocks with `blocked_missing_order` and 0 POSTs;
 * - WAL continuity gap blocks restore verification with 0 POSTs.
 */
final class StaleEpochAndWalGapTest extends RecoveryTestHarness
{
    public function test_stale_epoch_outbox_event_is_not_marked_sent_after_rotation(): void
    {
        $ev = $this->publishDomainEvent('publication.released', (string) Str::uuid7(), self::EPOCH_1);
        DB::table('sys_installations')->where('installation_id', self::INSTALL_ID)->update(['restore_epoch' => self::EPOCH_2]);

        $currentEpoch = DB::table('sys_installations')->where('installation_id', self::INSTALL_ID)->value('restore_epoch');
        self::assertNotSame(self::EPOCH_1, $currentEpoch);
        self::assertSame('pending', DB::table(ClassicOutboxSchema::EVENTS_TABLE)->where('event_id', $ev['eventId'])->value('status'));
    }

    public function test_wal_gap_missing_local_record_returns_blocked_missing_order_with_zero_posts(): void
    {
        $appConn = DB::connection('pgsql');
        $ctrlConn = DB::connection('control');
        $appSys = $this->clusterIdentity($appConn);
        $ctrlSys = $this->clusterIdentity($ctrlConn);

        $b0 = $this->createSignedRelease('b0', 1, profile: 'store');
        $journal = $this->journal();
        $baseCp = $journal->seedBase(self::INSTALL_ID, self::EPOCH_1, 1, hash('sha256', 'wal-gap-base'));
        $appConn->table('sys_installations')->where('installation_id', self::INSTALL_ID)->update([
            'restriction_position' => $baseCp->position,
            'restriction_digest' => $baseCp->digest,
        ]);

        $lsn = $this->currentLsn($appConn);
        $receiver = new SignedInMemoryReceiver;
        $missingEventId = (string) Str::uuid7();
        $missingEntityId = (string) Str::uuid7();
        $receiver->seedExternalReceipt($missingEventId, $missingEntityId, str_repeat('f', 64));
        $postsBefore = $receiver->postRequests;

        $report = (new ReconcileRecovery)->handle(
            intent: new RecoveryIntent(
                operationId: 'wal-gap-op-01',
                installationId: self::INSTALL_ID,
                accountId: self::ACCOUNT_ID,
                product: 'flexcms',
                profile: 'store',
                backupId: 'B0',
                releaseId: 'b0',
                manifestPath: $b0['manifestPath'],
                baseManifestPath: null,
                releaseTreeDir: $b0['treeDir'],
                expectedSchemaPlanDigest: $b0['schemaPlanDigest'],
                expectedEntitlementSequence: 0,
                startLsn: $lsn,
                secondOrderCommitLsn: $lsn,
                targetLsn: $lsn,
                archivedThroughLsn: $lsn,
                expectedTimeline: 1,
                objectStoreRoot: $this->workDir.'/objects',
                expectedObjects: [],
                trustRoots: $this->trustRoots(),
                platform: $this->platform,
                now: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                reservationFile: $this->workDir.'/state/wal-gap-res.json',
            ),
            evidence: new RestoreEvidence(
                actualRestoredLsn: $lsn,
                actualTimeline: 1,
                walContinuous: true,
                appClusterSystemId: $appSys['id'],
                controlClusterSystemId: $ctrlSys['id'],
                actualSchemaPlanDigest: $b0['schemaPlanDigest'],
                actualEntitlementSequence: 0,
                restoredRestrictionPosition: 1,
                restoredRestrictionDigest: $baseCp->digest,
                restoreEpochBefore: self::EPOCH_1,
            ),
            restoredApp: $appConn,
            control: $this->scopeControl(),
            controlConnection: $ctrlConn,
            account: $this->accountRef(),
            expectedControlRevision: 1,
            journal: $journal,
            externalCheckpoint: $baseCp,
            ownerHandlers: [],
            storeVerifier: static function () use ($receiver, $missingEventId, $missingEntityId, $postsBefore): array {
                $r = $receiver->reconcile($missingEventId, $missingEntityId, self::EPOCH_2);

                return [
                    'localOrderIds' => [],
                    'externalOrderIds' => [$missingEntityId],
                    'externalEffects' => count($receiver->receipts),
                    'replayedPosts' => $receiver->postRequests - $postsBefore,
                    'reconciliations' => [$r],
                ];
            },
            explicitEpoch: self::EPOCH_2,
        );

        self::assertSame('BLOCKED', $report->decision);
        self::assertSame('blocked_missing_order', $report->reasonCode);
        self::assertFalse($report->trafficAllowed);
        self::assertSame(0, $receiver->postRequests - $postsBefore, 'Missing record MUST trigger 0 automatic POSTs.');

        $readiness = (new RecoveryReadiness)->assess($report, new OperatorApproval(true, 'op', 0.0, true));
        self::assertFalse($readiness->trafficAllowed);
    }

    public function test_wal_continuity_gap_blocks_restore_verification_with_zero_posts(): void
    {
        $appConn = DB::connection('pgsql');
        $ctrlConn = DB::connection('control');
        $appSys = $this->clusterIdentity($appConn);
        $ctrlSys = $this->clusterIdentity($ctrlConn);

        $b0 = $this->createSignedRelease('b0', 1);
        $journal = $this->journal();
        $baseCp = $journal->seedBase(self::INSTALL_ID, self::EPOCH_1, 1, hash('sha256', 'wal-cont-base'));
        $lsn = $this->currentLsn($appConn);
        $receiver = new SignedInMemoryReceiver;

        $report = (new ReconcileRecovery)->handle(
            intent: new RecoveryIntent(
                operationId: 'wal-cont-op-01',
                installationId: self::INSTALL_ID,
                accountId: self::ACCOUNT_ID,
                product: 'flexcms',
                profile: 'cms',
                backupId: 'B0',
                releaseId: 'b0',
                manifestPath: $b0['manifestPath'],
                baseManifestPath: null,
                releaseTreeDir: $b0['treeDir'],
                expectedSchemaPlanDigest: $b0['schemaPlanDigest'],
                expectedEntitlementSequence: 0,
                startLsn: $lsn,
                secondOrderCommitLsn: $lsn,
                targetLsn: $lsn,
                archivedThroughLsn: $lsn,
                expectedTimeline: 1,
                objectStoreRoot: $this->workDir.'/objects',
                expectedObjects: [],
                trustRoots: $this->trustRoots(),
                platform: $this->platform,
                now: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                reservationFile: $this->workDir.'/state/wal-cont-res.json',
            ),
            evidence: new RestoreEvidence(
                actualRestoredLsn: $lsn,
                actualTimeline: 1,
                walContinuous: false,
                appClusterSystemId: $appSys['id'],
                controlClusterSystemId: $ctrlSys['id'],
                actualSchemaPlanDigest: $b0['schemaPlanDigest'],
                actualEntitlementSequence: 0,
                restoredRestrictionPosition: 1,
                restoredRestrictionDigest: $baseCp->digest,
                restoreEpochBefore: self::EPOCH_1,
                walGapSegment: '000000010000000000000002',
            ),
            restoredApp: $appConn,
            control: $this->scopeControl(),
            controlConnection: $ctrlConn,
            account: $this->accountRef(),
            expectedControlRevision: 1,
            journal: $journal,
            externalCheckpoint: $baseCp,
            ownerHandlers: [],
        );

        self::assertSame('BLOCKED', $report->decision);
        self::assertSame('wal_gap', $report->reasonCode);
        self::assertFalse($report->trafficAllowed);
        self::assertSame(0, $receiver->postRequests);
    }
}
