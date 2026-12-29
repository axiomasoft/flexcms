<?php

declare(strict_types=1);

namespace Tests\Acceptance\Recovery;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\System\Recovery\Data\OperatorApproval;
use FlexCMS\System\Recovery\Data\RecoveryIntent;
use FlexCMS\System\Recovery\Data\RestoreEvidence;
use FlexCMS\System\Recovery\ReconcileRecovery;
use FlexCMS\System\Recovery\RecoveryReadiness;
use FlexStore\Core\Events\DeliveryException;
use FlexStore\Core\Events\OrderPlacedConsumer;
use FlexStore\Core\Events\SignedExchange;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/RecoveryTestHarness.php';

/**
 * Negative recovery controls:
 * - Late signed response from previous epoch e1 rejected with `stale_epoch_response`;
 * - External receipt for missing local order blocks with `blocked_missing_order` and 0 POSTs;
 * - WAL continuity gap blocks restore verification with 0 POSTs.
 */
final class StaleEpochAndWalGapTest extends RecoveryTestHarness
{
    public function test_late_signed_response_from_previous_epoch_is_rejected_as_stale_epoch_response(): void
    {
        $receiver = new SignedInMemoryReceiver(self::KEY_ID, self::REPLY_SECRET, self::SOURCE);
        $dispatcher = $this->bindReceiver($receiver);
        $order = $this->placeOrder('stale-epoch-order', 'guest-stale');
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $consumer = $this->app()->make(OrderPlacedConsumer::class);
        $attempt = $consumer->buildAttempt($order['eventId'], $order['orderId'], 1, self::EPOCH_1, $now);
        $ts = $now->getTimestamp();
        $reply = $receiver->send('POST', 'http://127.0.0.1:18080'.$attempt->canonicalPath, [
            'X-Key-Id' => self::KEY_ID,
            'X-Timestamp' => (string) $ts,
            'X-Delivery-Id' => $attempt->deliveryId,
            'X-Attempt-Id' => $attempt->attemptId,
            'X-Signature' => SignedExchange::sign(
                SignedExchange::signingString(self::KEY_ID, 'POST', $attempt->canonicalPath, '-', $ts, $attempt->deliveryId, $attempt->attemptId, $attempt->eventSha256),
                self::SEND_SECRET,
            ),
        ], $attempt->rawBody, 5);
        self::assertSame(201, $reply['status']);

        // Rotate installation restore_epoch e1 -> e2
        DB::table('sys_installations')->where('installation_id', self::INSTALL_ID)->update(['restore_epoch' => self::EPOCH_2]);

        try {
            $dispatcher->applyCapturedResponse($attempt, 'POST', $reply['status'], $reply['headers'], $reply['body'], $now->modify('+10 seconds'));
            self::fail('Expected stale_epoch_response for delayed e1 reply.');
        } catch (DeliveryException $e) {
            self::assertSame('stale_epoch_response', $e->reasonCode);
        }

        // Local outbox must NOT have been marked delivered by the stale response
        self::assertNull(DB::table('cmz_outbox_messages')->where('event_id', $order['eventId'])->value('delivered_at'));
    }

    public function test_wal_gap_missing_local_order_returns_blocked_missing_order_with_zero_posts(): void
    {
        $appConn = DB::connection('pgsql');
        $ctrlConn = DB::connection('control');
        $appSys = $this->clusterIdentity($appConn);
        $ctrlSys = $this->clusterIdentity($ctrlConn);

        $b0 = $this->createSignedRelease('b0', 1);
        $journal = $this->journal();
        $baseCp = $journal->seedBase(self::INSTALL_ID, self::EPOCH_1, 1, hash('sha256', 'wal-gap-base'));
        $appConn->table('sys_installations')->where('installation_id', self::INSTALL_ID)->update([
            'restriction_position' => $baseCp->position,
            'restriction_digest' => $baseCp->digest,
        ]);

        $lsn = $this->currentLsn($appConn);
        $receiver = new SignedInMemoryReceiver(self::KEY_ID, self::REPLY_SECRET, self::SOURCE);
        $missingEventId = (string) Str::uuid7();
        $missingOrderId = (string) Str::uuid7();
        $receiver->seedExternalReceipt($missingEventId, $missingOrderId, str_repeat('f', 64));
        $postsBefore = $receiver->postRequests;

        $dispatcher = $this->bindReceiver($receiver);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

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
                now: $now,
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
            storeVerifier: static function () use ($dispatcher, $receiver, $missingEventId, $missingOrderId, $postsBefore, $now): array {
                $r = $dispatcher->reconcile($missingEventId, $missingOrderId, $now);

                return [
                    'localOrderIds' => [],
                    'externalOrderIds' => [$missingOrderId],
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
        self::assertSame(0, $receiver->postRequests - $postsBefore, 'Missing order MUST trigger 0 automatic POSTs.');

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

        $receiver = new SignedInMemoryReceiver(self::KEY_ID, self::REPLY_SECRET, self::SOURCE);
        $this->bindReceiver($receiver);

        $report = (new ReconcileRecovery)->handle(
            intent: new RecoveryIntent(
                operationId: 'wal-cont-op-01',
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
