<?php

declare(strict_types=1);

namespace Tests\Acceptance\Recovery;

use CoreX\Media\Console\ReplayTombstonesCommand;
use CoreX\Media\Data\AssetUpload;
use CoreX\Media\Revocation\TombstoneReplayer;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\System\Control\IndependentControlStore;
use FlexCMS\System\Recovery\Data\OperatorApproval;
use FlexCMS\System\Recovery\Data\RecordedRestriction;
use FlexCMS\System\Recovery\Data\RecoveryIntent;
use FlexCMS\System\Recovery\Data\RestoreEvidence;
use FlexCMS\System\Recovery\Data\RestrictionIntent;
use FlexCMS\System\Recovery\Data\RestrictionReceipt;
use FlexCMS\System\Recovery\ReconcileRecovery;
use FlexCMS\System\Recovery\RecoveryReadiness;
use FlexCMS\System\Recovery\VerifyRestoredSet;
use FlexStore\Core\Events\OrderPlacedConsumer;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

require_once __DIR__.'/RecoveryTestHarness.php';

/**
 * J8-B: Full PITR recovery cycle across two independent PG 17 clusters
 * (`pg-app` :55431 and `pg-control` :55432):
 *   close -> drain -> VerifyRestoredSet -> RotateRestoreEpoch (e1 -> e2)
 *   -> ReplayRestrictions (intent + confirmed + TombstoneReplayer)
 *   -> reopen -> VerifyOutcomes (GET-only reconcile, 0 replayed POSTs)
 *   -> RecoveryReadiness (rto <= 1800s).
 */
final class PitrDisasterRecoveryTest extends RecoveryTestHarness
{
    public function test_j8b_pitr_recovery_on_two_pg17_clusters_preserves_order_and_revocation(): void
    {
        $appConn = DB::connection('pgsql');
        $ctrlConn = DB::connection('control');

        // 1. Verify physical independence of pg-app (:55431) and pg-control (:55432)
        $appSys = $this->clusterIdentity($appConn);
        $ctrlSys = $this->clusterIdentity($ctrlConn);
        self::assertNotSame($appSys['id'], $ctrlSys['id'], 'pg-app and pg-control MUST be independent clusters.');

        $vector = $this->loadRecoveryGoldenVector();
        self::assertSame('flexcms.vector.recovery-and-sitebundle.v2', $vector['format']);

        $topoFile = $this->workDir.'/topology.json';
        file_put_contents($topoFile, json_encode([
            'deploymentId' => self::DEPLOYMENT_ID,
            'app' => ['systemIdentifier' => $appSys['id'], 'database' => $appSys['db'], 'recoveryGroup' => 'rg-app-01'],
            'control' => ['systemIdentifier' => $ctrlSys['id'], 'database' => $ctrlSys['db'], 'recoveryGroup' => 'rg-control-01'],
        ], JSON_THROW_ON_ERROR));
        $topo = new IndependentControlStore($topoFile);
        $topo->application($appConn);
        $topo->verify($ctrlConn, self::DEPLOYMENT_ID);

        try {
            $topo->verify($appConn, self::DEPLOYMENT_ID);
            self::fail('Aliased control connection must be rejected.');
        } catch (RuntimeException $e) {
            self::assertSame('system.control_aliases_app_cluster', $e->getMessage());
        }

        // 2. Seed B0 baseline: signed release b0, media asset, journal base checkpoint
        $b0 = $this->createSignedRelease('b0', 1, [1, 2], [1, 2]);
        $assets = $this->assetManager();
        $siteCtx = $this->siteContext(self::EPOCH_1);
        $jpeg = $this->makeJpeg();
        $asset = $assets->upload($siteCtx, new AssetUpload(
            requestKey: 'j8b-asset',
            originalName: 'photo.jpg',
            bytes: $jpeg,
            declaredMimeType: 'image/jpeg',
            kind: 'image',
        ));
        $blobKey = $asset->blobId !== null ? $assets->blobStorageKey($asset->blobId) : null;
        $expectedObjects = [];
        if ($blobKey !== null && is_file($this->workDir.'/objects/'.$blobKey)) {
            $expectedObjects[$blobKey] = (string) hash_file('sha256', $this->workDir.'/objects/'.$blobKey);
        }

        $journal = $this->journal();
        $baseCp = $journal->seedBase(self::INSTALL_ID, self::EPOCH_1, 1, hash('sha256', 'j8b-base-cp'));
        $appConn->table('sys_installations')->where('installation_id', self::INSTALL_ID)->update([
            'restriction_position' => $baseCp->position,
            'restriction_digest' => $baseCp->digest,
        ]);

        $startLsn = $this->currentLsn($appConn);

        // 3. Place Order #3 (already delivered) and Order #4 (external receipt committed in e1)
        $receiver = new SignedInMemoryReceiver(self::KEY_ID, self::REPLY_SECRET, self::SOURCE);
        $dispatcher = $this->bindReceiver($receiver);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $order3 = $this->placeOrder('j8b-order-3', 'guest-j8b-3');
        $relay3 = $dispatcher->relay(batch: 10, now: $now->modify('+5 seconds'));
        self::assertSame(1, $relay3['delivered'], json_encode($relay3, JSON_THROW_ON_ERROR));

        $order4 = $this->placeOrder('j8b-order-4', 'guest-j8b-4');
        // Deliver Order #4 directly to external receiver in e1 without marking local outbox delivered
        $event4Body = OrderPlacedConsumer::canonicalEventBody(self::SOURCE, $order4['eventId'], self::SCOPE_REF, $order4['orderId'], true);
        $receiver->seedExternalReceipt($order4['eventId'], $order4['orderId'], hash('sha256', $event4Body));
        $receiver->postRequests++; // counts original e1 delivery

        $commitLsn = $this->currentLsn($appConn);
        $targetLsn = $commitLsn;

        // 4. Record media revocation AFTER B0 in external RestrictionJournal (intent + confirmed pair)
        $changeId = (string) Str::uuid7();
        $journal->begin(new RestrictionIntent(
            installationId: self::INSTALL_ID,
            restoreEpoch: self::EPOCH_1,
            changeId: $changeId,
            siteId: self::SITE_ID,
            owner: 'media',
            objectRef: 'source:'.$asset->id,
            action: 'revoke',
            recordedAt: '2026-12-30T00:01:00Z',
        ));
        $journal->confirm(new RestrictionReceipt(
            installationId: self::INSTALL_ID,
            restoreEpoch: self::EPOCH_1,
            changeId: $changeId,
            siteId: self::SITE_ID,
            owner: 'media',
            objectRef: 'source:'.$asset->id,
            action: 'revoke',
            appliedPosition: 2,
            recordedAt: '2026-12-30T00:01:01Z',
            postconditionDigest: hash('sha256', 'revoked-'.$asset->id),
        ));
        $externalCp = $journal->checkpoint(self::INSTALL_ID);
        self::assertSame(3, $externalCp->position);
        $archivedLsn = $this->currentLsn($appConn);

        // Confirm asset is still active in restored DB snapshot prior to replay
        self::assertFalse($assets->isRevoked($siteCtx, $asset->id));

        // 5. Execute strict J8-B recovery chain via ReconcileRecovery
        $intent = new RecoveryIntent(
            operationId: 'j8b-op-01',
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
            startLsn: $startLsn,
            secondOrderCommitLsn: $commitLsn,
            targetLsn: $targetLsn,
            archivedThroughLsn: $archivedLsn,
            expectedTimeline: 1,
            objectStoreRoot: $this->workDir.'/objects',
            expectedObjects: $expectedObjects,
            trustRoots: $this->trustRoots(),
            platform: $this->platform,
            now: $now,
            reservationFile: $this->workDir.'/state/epoch-reservation.json',
        );
        $evidence = new RestoreEvidence(
            actualRestoredLsn: $targetLsn,
            actualTimeline: 1,
            walContinuous: true,
            appClusterSystemId: $appSys['id'],
            controlClusterSystemId: $ctrlSys['id'],
            actualSchemaPlanDigest: $b0['schemaPlanDigest'],
            actualEntitlementSequence: 0,
            restoredRestrictionPosition: 1,
            restoredRestrictionDigest: $baseCp->digest,
            restoreEpochBefore: self::EPOCH_1,
        );

        $revoker = $this->revoker();
        $replayer = $this->tombstoneReplayer();
        $app = $this->app();
        $tombstoneFile = $this->workDir.'/state/external-tombstones.json';
        $postsBeforeReconcile = $receiver->postRequests;
        $reconciledTime = $now->modify('+5 seconds');

        $report = (new ReconcileRecovery)->handle(
            intent: $intent,
            evidence: $evidence,
            restoredApp: $appConn,
            control: $this->scopeControl(),
            controlConnection: $ctrlConn,
            account: $this->accountRef(),
            expectedControlRevision: 1,
            journal: $journal,
            externalCheckpoint: $externalCp,
            ownerHandlers: [
                'media' => function (ConnectionInterface $conn, RecordedRestriction $rec) use ($revoker, $replayer, $app, $tombstoneFile): int {
                    if (str_starts_with($rec->objectRef, 'source:')) {
                        $fileId = substr($rec->objectRef, 7);
                        $epoch2Ctx = $this->siteContext(self::EPOCH_2);
                        $receipt = $revoker->revoke($epoch2Ctx, $fileId, 'pitr_j8b_revoke', (string) Str::uuid7());
                        file_put_contents($tombstoneFile, json_encode([[
                            'installationId' => self::INSTALL_ID,
                            'scopeType' => 'site',
                            'scopeId' => self::SITE_ID,
                            'fileId' => $fileId,
                            'reason' => $receipt->reason,
                            'restoreEpoch' => self::EPOCH_2,
                        ]], JSON_THROW_ON_ERROR));
                        $app->instance(TombstoneReplayer::class, $replayer);
                        $cmd = new ReplayTombstonesCommand;
                        $cmd->setLaravel($app);
                        $exit = $cmd->run(new ArrayInput([
                            '--epoch' => self::EPOCH_2,
                            '--installation' => self::INSTALL_ID,
                            '--source' => $tombstoneFile,
                        ]), new BufferedOutput);
                        self::assertSame(Command::SUCCESS, $exit);

                        return 1;
                    }

                    return 0;
                },
            ],
            storeVerifier: static function () use ($dispatcher, $receiver, $order3, $order4, $postsBeforeReconcile, $reconciledTime): array {
                $r3 = $dispatcher->reconcile($order3['eventId'], $order3['orderId'], $reconciledTime);
                $r4 = $dispatcher->reconcile($order4['eventId'], $order4['orderId'], $reconciledTime);

                return [
                    'localOrderIds' => [$order3['orderId'], $order4['orderId']],
                    'externalOrderIds' => [$order3['orderId'], $order4['orderId']],
                    'externalEffects' => count($receiver->receipts),
                    'replayedPosts' => $receiver->postRequests - $postsBeforeReconcile,
                    'reconciliations' => [$r3, $r4],
                ];
            },
            explicitEpoch: self::EPOCH_2,
        );

        self::assertSame('CONTINUE_RECONCILIATION', $report->decision, $report->reasonCode);
        self::assertFalse($report->trafficAllowed, 'Traffic stays closed until operator approval.');
        self::assertLessThanOrEqual(1800.0, $report->rtoSeconds);
        self::assertGreaterThanOrEqual(0, VerifyRestoredSet::compareLsn($targetLsn, $startLsn));

        // Verify used_epochs contains BOTH e1 and e2 permanently on pg-control
        self::assertNotNull($report->route);
        self::assertSame([self::EPOCH_1, self::EPOCH_2], $report->route->usedEpochs);
        self::assertSame(4, $report->route->controlRevision);
        self::assertSame('open', $report->route->mode);

        // Verify Orders #3 & #4 intact and ZERO replayed POSTs
        self::assertSame(2, $appConn->table('cmz_orders')->whereIn('id', [$order3['orderId'], $order4['orderId']])->count());
        self::assertSame(0, $receiver->postRequests - $postsBeforeReconcile);
        self::assertSame(2, $receiver->getRequests);

        // Verify revoked asset stays revoked (410 semantics) and tombstone exists with replayed_at for e2
        self::assertTrue($assets->isRevoked($siteCtx, $asset->id));
        self::assertSame(
            1,
            $appConn->table('med_tombstones')
                ->where('file_id', $asset->id)
                ->where('restore_epoch', self::EPOCH_2)
                ->whereNotNull('replayed_at')
                ->count(),
        );

        // RecoveryReadiness requires operator approval
        $gate = new RecoveryReadiness;
        self::assertFalse($gate->assess($report, new OperatorApproval(false, '', 0.0, true))->trafficAllowed);
        $decision = $gate->assess($report, new OperatorApproval(true, 'op-j8b', 0.0, true, ['media410' => true, 'ordersIntact' => true]));
        self::assertTrue($decision->trafficAllowed, implode(',', $decision->blockingReasons));
    }
}
