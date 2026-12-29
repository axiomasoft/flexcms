<?php

declare(strict_types=1);

namespace Tests\Acceptance\Recovery;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\System\Recovery\Data\AuthenticatedCheckpoint;
use FlexCMS\System\Recovery\Data\RecoveryIntent;
use FlexCMS\System\Recovery\Data\RestoreEvidence;
use FlexCMS\System\Recovery\Data\RestrictionIntent;
use FlexCMS\System\Recovery\ReconcileRecovery;
use FlexCMS\System\Recovery\RecoveryException;
use FlexCMS\Trust\Verify\CanonicalJson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/RecoveryTestHarness.php';

/**
 * Negative recovery controls for the external C10 restriction journal:
 * - `confirmed` without prior `intent` halts recovery (`missing_intent_phase`) and keeps route closed;
 * - unconfirmed `intent` revokes local access fail-closed and keeps traffic closed;
 * - unknown restriction owner halts recovery (`unknown_owner`) and keeps route closed.
 */
final class MissingIntentPhaseTest extends RecoveryTestHarness
{
    public function test_confirmed_record_without_intent_phase_halts_recovery_and_keeps_traffic_closed(): void
    {
        $appConn = DB::connection('pgsql');
        $ctrlConn = DB::connection('control');
        $appSys = $this->clusterIdentity($appConn);
        $ctrlSys = $this->clusterIdentity($ctrlConn);

        $b0 = $this->createSignedRelease('b0', 1);
        $secret = str_repeat('s', 32);
        $journal = $this->journal();
        $baseCp = $journal->seedBase(self::INSTALL_ID, self::EPOCH_1, 1, hash('sha256', 'missing-intent-base'));
        $appConn->table('sys_installations')->where('installation_id', self::INSTALL_ID)->update([
            'restriction_position' => $baseCp->position,
            'restriction_digest' => $baseCp->digest,
        ]);

        // Craft an HMAC-valid, hash-chained `confirmed` record at pos=2 with NO prior `intent`!
        $changeId = (string) Str::uuid7();
        $rawBytes = json_encode([
            'format' => 'restriction.v1',
            'installationId' => self::INSTALL_ID,
            'position' => 2,
            'previous' => 1,
            'previousDigest' => $baseCp->digest,
            'stage' => 'confirmed',
            'restoreEpoch' => self::EPOCH_1,
            'changeId' => $changeId,
            'siteId' => self::SITE_ID,
            'owner' => 'media',
            'objectRef' => 'source:'.Str::uuid7(),
            'action' => 'revoke',
            'recordedAt' => '2026-12-30T00:05:00Z',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $digest = hash('sha256', $rawBytes);
        $mac = hash_hmac('sha256', "record.v1\n{$digest}\n{$rawBytes}", $secret);

        $instDir = $this->workDir.'/c10/'.self::INSTALL_ID;
        file_put_contents($instDir.'/pos-00000002.json', CanonicalJson::encode([
            'rawBytes' => $rawBytes,
            'digest' => $digest,
            'mac' => $mac,
        ])."\n");
        $cpMac = hash_hmac('sha256', 'checkpoint.v1'."\n".self::INSTALL_ID."\n".self::EPOCH_1."\n2\n".$digest, $secret);
        file_put_contents($instDir.'/checkpoint.json', CanonicalJson::encode([
            'installationId' => self::INSTALL_ID,
            'restoreEpoch' => self::EPOCH_1,
            'position' => 2,
            'digest' => $digest,
            'mac' => $cpMac,
        ])."\n");

        $externalCp = new AuthenticatedCheckpoint(self::INSTALL_ID, self::EPOCH_1, 2, $digest, $cpMac);
        $lsn = $this->currentLsn($appConn);

        try {
            (new ReconcileRecovery)->handle(
                intent: new RecoveryIntent(
                    operationId: 'missing-intent-op',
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
                    reservationFile: $this->workDir.'/state/missing-intent-res.json',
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
                externalCheckpoint: $externalCp,
                ownerHandlers: ['media' => static fn (): int => 1],
                explicitEpoch: self::EPOCH_2,
            );
            self::fail('Expected missing_intent_phase exception.');
        } catch (RecoveryException $e) {
            self::assertSame('missing_intent_phase', $e->reasonCode);
        }

        // Traffic MUST stay closed and restriction_position MUST NOT advance
        self::assertSame('closed', $this->scopeControl()->resolve($this->accountRef())->mode);
        self::assertSame(1, (int) $appConn->table('sys_installations')->where('installation_id', self::INSTALL_ID)->value('restriction_position'));
    }

    public function test_unconfirmed_intent_revokes_access_and_keeps_traffic_closed(): void
    {
        $appConn = DB::connection('pgsql');
        $ctrlConn = DB::connection('control');
        $appSys = $this->clusterIdentity($appConn);
        $ctrlSys = $this->clusterIdentity($ctrlConn);

        $b0 = $this->createSignedRelease('b0', 1);
        $journal = $this->journal();
        $baseCp = $journal->seedBase(self::INSTALL_ID, self::EPOCH_1, 1, hash('sha256', 'unconfirmed-base'));
        $appConn->table('sys_installations')->where('installation_id', self::INSTALL_ID)->update([
            'restriction_position' => $baseCp->position,
            'restriction_digest' => $baseCp->digest,
        ]);

        $targetRef = 'source:'.Str::uuid7();
        $journal->begin(new RestrictionIntent(
            installationId: self::INSTALL_ID,
            restoreEpoch: self::EPOCH_1,
            changeId: (string) Str::uuid7(),
            siteId: self::SITE_ID,
            owner: 'media',
            objectRef: $targetRef,
            action: 'revoke',
            recordedAt: '2026-12-30T00:05:00Z',
        ));
        self::assertFalse($journal->permits(self::INSTALL_ID, self::SITE_ID, 'media', $targetRef));

        $externalCp = $journal->checkpoint(self::INSTALL_ID);
        $lsn = $this->currentLsn($appConn);
        $handlerCalled = 0;

        $report = (new ReconcileRecovery)->handle(
            intent: new RecoveryIntent(
                operationId: 'unconfirmed-op',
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
                reservationFile: $this->workDir.'/state/unconfirmed-res.json',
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
            externalCheckpoint: $externalCp,
            ownerHandlers: ['media' => static function () use (&$handlerCalled): int {
                $handlerCalled++;

                return 1;
            }],
            explicitEpoch: self::EPOCH_2,
        );

        self::assertSame(1, $handlerCalled, 'Pending intent must still close local access.');
        self::assertSame('BLOCKED', $report->decision);
        self::assertSame('unconfirmed_restriction_intent', $report->reasonCode);
        self::assertFalse($report->trafficAllowed);
        self::assertSame('closed', $this->scopeControl()->resolve($this->accountRef())->mode);
    }

    public function test_unknown_restriction_owner_halts_recovery(): void
    {
        $appConn = DB::connection('pgsql');
        $ctrlConn = DB::connection('control');
        $appSys = $this->clusterIdentity($appConn);
        $ctrlSys = $this->clusterIdentity($ctrlConn);

        $b0 = $this->createSignedRelease('b0', 1);
        $journal = $this->journal();
        $baseCp = $journal->seedBase(self::INSTALL_ID, self::EPOCH_1, 1, hash('sha256', 'unknown-owner-base'));
        $appConn->table('sys_installations')->where('installation_id', self::INSTALL_ID)->update([
            'restriction_position' => $baseCp->position,
            'restriction_digest' => $baseCp->digest,
        ]);

        $journal->begin(new RestrictionIntent(
            installationId: self::INSTALL_ID,
            restoreEpoch: self::EPOCH_1,
            changeId: (string) Str::uuid7(),
            siteId: self::SITE_ID,
            owner: 'extensions',
            objectRef: 'pkg.demo',
            action: 'revoke',
            recordedAt: '2026-12-30T00:05:00Z',
        ));
        $externalCp = $journal->checkpoint(self::INSTALL_ID);
        $lsn = $this->currentLsn($appConn);

        try {
            (new ReconcileRecovery)->handle(
                intent: new RecoveryIntent(
                    operationId: 'unknown-owner-op',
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
                    reservationFile: $this->workDir.'/state/unknown-owner-res.json',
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
                externalCheckpoint: $externalCp,
                ownerHandlers: ['media' => static fn (): int => 1],
                explicitEpoch: self::EPOCH_2,
            );
            self::fail('Expected unknown_owner exception.');
        } catch (RecoveryException $e) {
            self::assertSame('unknown_owner', $e->reasonCode);
        }

        self::assertSame('closed', $this->scopeControl()->resolve($this->accountRef())->mode);
    }
}
