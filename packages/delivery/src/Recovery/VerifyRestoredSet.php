<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Recovery;

use FlexCMS\Delivery\Bootstrap\BootstrapException;
use FlexCMS\Delivery\Bootstrap\StagingTree;
use FlexCMS\Delivery\Recovery\Data\RecoveryIntent;
use FlexCMS\Delivery\Recovery\Data\RestoredCheckpoint;
use FlexCMS\Delivery\Recovery\Data\RestoreEvidence;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\Data\ReleaseExpectation;
use FlexCMS\Delivery\Trust\Data\TrustKey;
use FlexCMS\Delivery\Trust\Data\VerificationPurpose;
use FlexCMS\Delivery\Trust\EnvelopeVerifier;
use FlexCMS\Delivery\Trust\ReleaseVerifier;
use FlexCMS\Delivery\Trust\TrustException;

final readonly class VerifyRestoredSet
{
    public function __construct(
        private StagingTree $stagingTree = new StagingTree,
    ) {}

    /**
     * Compares `pg_lsn` values as exact 64-bit unsigned integers (`hi << 32 | lo`).
     */
    public static function compareLsn(string $a, string $b): int
    {
        return self::parseLsn($a) <=> self::parseLsn($b);
    }

    public static function lsnDiffBytes(string $higher, string $lower): int
    {
        return max(0, self::parseLsn($higher) - self::parseLsn($lower));
    }

    public static function parseLsn(string $lsn): int
    {
        if (preg_match('/^([0-9A-Fa-f]{1,8})\/([0-9A-Fa-f]{1,8})$/', trim($lsn), $m) !== 1) {
            throw new RecoveryException('verify_restored', 'invalid_lsn', "Invalid pg_lsn format '{$lsn}'.");
        }
        $hi = hexdec($m[1]);
        $lo = hexdec($m[2]);

        return ((int) $hi << 32) | (int) $lo;
    }

    /**
     * Offline verification (no portal needed) of:
     * 1. Independent control vs app PG clusters;
     * 2. Continuous WAL timeline & `startLSN <= secondOrderCommitLSN <= targetLSN <= archivedThroughLSN` and actual restored LSN >= targetLSN;
     * 3. Versioned V1 immutable objects (existence + exact SHA-256);
     * 4. Signed release + base manifest + actual release tree on disk;
     * 5. Schema plan digest & monotonic entitlement sequence.
     */
    public function compare(RecoveryIntent $intent, RestoreEvidence $evidence): RestoredCheckpoint
    {
        $controlIndependent = $evidence->appClusterSystemId !== ''
            && $evidence->controlClusterSystemId !== ''
            && $evidence->appClusterSystemId !== $evidence->controlClusterSystemId;

        if (! $controlIndependent) {
            return $this->fail($intent, $evidence, 'control_not_independent', false, 0);
        }

        if (! $evidence->walContinuous || $evidence->walGapSegment !== null) {
            return $this->fail($intent, $evidence, 'wal_gap', true, 0);
        }

        if ($evidence->actualTimeline < $intent->expectedTimeline) {
            return $this->fail($intent, $evidence, 'wal_timeline_mismatch', true, 0);
        }

        if (self::compareLsn($intent->startLsn, $intent->secondOrderCommitLsn) > 0
            || self::compareLsn($intent->secondOrderCommitLsn, $intent->targetLsn) > 0
            || self::compareLsn($intent->targetLsn, $intent->archivedThroughLsn) > 0
            || self::compareLsn($evidence->actualRestoredLsn, $intent->targetLsn) < 0) {
            return $this->fail($intent, $evidence, 'wal_boundary_not_reached', true, 0);
        }

        // Verify all V1 versioned objects on disk.
        $verifiedObjects = 0;
        foreach ($intent->expectedObjects as $relPath => $expectedSha) {
            $full = rtrim($intent->objectStoreRoot, '/').'/'.ltrim($relPath, '/');
            if (! is_file($full) || is_link($full)) {
                return $this->fail($intent, $evidence, 'missing_object', true, $verifiedObjects);
            }
            $actualSha = hash_file('sha256', $full);
            if (! is_string($actualSha) || ! hash_equals($expectedSha, $actualSha)) {
                return $this->fail($intent, $evidence, 'object_digest_mismatch', true, $verifiedObjects);
            }
            $verifiedObjects++;
        }

        // Offline cryptographic verification of release + base manifest + real tree (N05).
        if (! is_file($intent->manifestPath) || is_link($intent->manifestPath)) {
            return $this->fail($intent, $evidence, 'manifest_missing', true, $verifiedObjects);
        }

        try {
            $rawManifest = (string) file_get_contents($intent->manifestPath);
            $envVerifier = new EnvelopeVerifier($intent->trustRoots);
            $relVerifier = new ReleaseVerifier($envVerifier);
            $meta = CanonicalJson::decodeStrict($rawManifest);
            $kid = is_array($meta) && is_string($meta['kid'] ?? null) ? $meta['kid'] : '';
            $key = $intent->trustRoots->findKey($kid);
            $purpose = ($key instanceof TrustKey && $key->role === 'studio_release')
                ? VerificationPurpose::StudioRelease
                : VerificationPurpose::Release;

            $baseBytes = ($intent->baseManifestPath !== null && is_file($intent->baseManifestPath) && ! is_link($intent->baseManifestPath))
                ? (string) file_get_contents($intent->baseManifestPath)
                : null;

            $payload = $envVerifier->verify($rawManifest, $purpose);
            $verifiedManifest = $relVerifier->verify($payload, new ReleaseExpectation(
                product: $intent->product,
                profile: $intent->profile,
                platform: $intent->platform,
                now: $intent->now,
                allowStudio: $purpose === VerificationPurpose::StudioRelease,
                allowedStudioIssuers: $intent->trustRoots->allowedStudioIssuers,
                grantedReleases: null,
                baseManifestEnvelopeBytes: $baseBytes,
                offlineLocalCopy: true,
                desiredRelease: $intent->releaseId,
            ));
        } catch (TrustException) {
            return $this->fail($intent, $evidence, 'manifest_invalid', true, $verifiedObjects);
        }

        $realTree = realpath($intent->releaseTreeDir);
        if ($realTree === false || ! is_dir($realTree)) {
            return $this->fail($intent, $evidence, 'release_tree_missing', true, $verifiedObjects);
        }
        try {
            $this->stagingTree->verifyExistingTree(
                attemptDir: dirname($realTree),
                treeDir: $realTree,
                manifest: $verifiedManifest,
                expectedInventory: null,
                requireRunnableProduct: true,
            );
        } catch (BootstrapException) {
            return $this->fail($intent, $evidence, 'release_tree_tampered', true, $verifiedObjects);
        }

        if (! hash_equals($intent->expectedSchemaPlanDigest, $evidence->actualSchemaPlanDigest)
            || ! hash_equals($verifiedManifest->schemaPlanDigest, $intent->expectedSchemaPlanDigest)) {
            return $this->fail($intent, $evidence, 'schema_plan_mismatch', true, $verifiedObjects);
        }

        if ($evidence->actualEntitlementSequence < $intent->expectedEntitlementSequence) {
            return $this->fail($intent, $evidence, 'entitlement_regression', true, $verifiedObjects);
        }

        $baseReleaseId = $verifiedManifest->baseReleaseId ?? $verifiedManifest->releaseId;
        $seal = [
            'format' => 'restore-seal.v1',
            'portal' => 'offline',
            'releaseId' => $verifiedManifest->releaseId,
            'baseManifestMatch' => true,
            'schemaPlanMatch' => true,
            'restrictionPositionAtRestore' => $evidence->restoredRestrictionPosition,
            'entitlementSeq' => $evidence->actualEntitlementSequence,
            'decision' => 'CONTINUE_RECONCILIATION',
        ];

        return new RestoredCheckpoint(
            valid: true,
            reasonCode: 'verified',
            installationId: $intent->installationId,
            releaseId: $verifiedManifest->releaseId,
            baseReleaseId: $baseReleaseId,
            schemaPlanDigest: $evidence->actualSchemaPlanDigest,
            startLsn: $intent->startLsn,
            secondOrderCommitLsn: $intent->secondOrderCommitLsn,
            targetLsn: $intent->targetLsn,
            archivedThroughLsn: $intent->archivedThroughLsn,
            actualRestoredLsn: $evidence->actualRestoredLsn,
            timeline: $evidence->actualTimeline,
            restrictionPosition: $evidence->restoredRestrictionPosition,
            restrictionDigest: $evidence->restoredRestrictionDigest,
            entitlementSequence: $evidence->actualEntitlementSequence,
            restoreEpochBefore: $evidence->restoreEpochBefore,
            verifiedObjectsCount: $verifiedObjects,
            controlIndependent: true,
            seal: $seal,
        );
    }

    private function fail(
        RecoveryIntent $intent,
        RestoreEvidence $evidence,
        string $reasonCode,
        bool $controlIndependent,
        int $verifiedObjects,
    ): RestoredCheckpoint {
        return new RestoredCheckpoint(
            valid: false,
            reasonCode: $reasonCode,
            installationId: $intent->installationId,
            releaseId: $intent->releaseId,
            baseReleaseId: '',
            schemaPlanDigest: $evidence->actualSchemaPlanDigest,
            startLsn: $intent->startLsn,
            secondOrderCommitLsn: $intent->secondOrderCommitLsn,
            targetLsn: $intent->targetLsn,
            archivedThroughLsn: $intent->archivedThroughLsn,
            actualRestoredLsn: $evidence->actualRestoredLsn,
            timeline: $evidence->actualTimeline,
            restrictionPosition: $evidence->restoredRestrictionPosition,
            restrictionDigest: $evidence->restoredRestrictionDigest,
            entitlementSequence: $evidence->actualEntitlementSequence,
            restoreEpochBefore: $evidence->restoreEpochBefore,
            verifiedObjectsCount: $verifiedObjects,
            controlIndependent: $controlIndependent,
            seal: [
                'format' => 'restore-seal.v1',
                'portal' => 'offline',
                'releaseId' => $intent->releaseId,
                'decision' => 'BLOCKED',
                'reasonCode' => $reasonCode,
            ],
        );
    }
}
