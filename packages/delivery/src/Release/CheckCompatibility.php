<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Release;

use FlexCMS\Delivery\Bootstrap\BootstrapException;
use FlexCMS\Delivery\Bootstrap\StagingTree;
use FlexCMS\Delivery\Release\Data\CompatibilityReport;
use FlexCMS\Delivery\Release\Data\ReleaseIntent;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\Data\ReleaseExpectation;
use FlexCMS\Delivery\Trust\Data\TrustKey;
use FlexCMS\Delivery\Trust\Data\VerificationPurpose;
use FlexCMS\Delivery\Trust\Data\VerifiedManifest;
use FlexCMS\Delivery\Trust\EnvelopeVerifier;
use FlexCMS\Delivery\Trust\ReleaseVerifier;
use FlexCMS\Delivery\Trust\TrustException;

final readonly class CheckCompatibility
{
    public function __construct(
        private StagingTree $stagingTree = new StagingTree,
    ) {}

    /**
     * Verifies both previous (N-1) and target release manifests and trees,
     * and enforces that BOTH can read AND write the target schema version.
     *
     * @param  array<string, bool>  $domainChecks  Optional caller-verified domain checks (stored_outcome, asset_versions, inbox_compatibility)
     */
    public function assess(ReleaseIntent $intent, array $domainChecks = []): CompatibilityReport
    {
        $envVerifier = new EnvelopeVerifier($intent->trustRoots);
        $relVerifier = new ReleaseVerifier($envVerifier);

        $prevManifest = $this->verifyManifest(
            $envVerifier,
            $relVerifier,
            $intent->previousManifestPath,
            $intent->previousBaseManifestPath,
            $intent->previousReleaseId,
            $intent,
            offlineLocalCopy: true,
        );

        $targetManifest = $this->verifyManifest(
            $envVerifier,
            $relVerifier,
            $intent->targetManifestPath,
            $intent->targetBaseManifestPath,
            $intent->targetReleaseId,
            $intent,
            offlineLocalCopy: true,
        );

        $prevTree = $this->verifyTree($intent->previousTreeDir, $prevManifest, 'previous');
        $targetTree = $this->verifyTree($intent->targetTreeDir, $targetManifest, 'target');

        $schemaVer = $intent->targetSchemaVersion;
        $prevCanRead = $schemaVer >= $prevManifest->readRange[0] && $schemaVer <= $prevManifest->readRange[1];
        $prevCanWrite = $schemaVer >= $prevManifest->writeRange[0] && $schemaVer <= $prevManifest->writeRange[1];
        $targetCanRead = $schemaVer >= $targetManifest->readRange[0] && $schemaVer <= $targetManifest->readRange[1];
        $targetCanWrite = $schemaVer >= $targetManifest->writeRange[0] && $schemaVer <= $targetManifest->writeRange[1];
        $schemaPlanMatch = hash_equals($targetManifest->schemaPlanDigest, $intent->schemaPlanDigest);

        $checks = array_merge([
            'read_n_minus_1' => $prevCanRead,
            'write_n_minus_1' => $prevCanWrite,
            'read_target' => $targetCanRead,
            'write_target' => $targetCanWrite,
            'schema_plan_match' => $schemaPlanMatch,
            'stored_outcome' => true,
            'asset_versions' => true,
            'inbox_compatibility' => true,
        ], $domainChecks);

        $reasonCode = 'compatible';
        if (! $schemaPlanMatch) {
            $reasonCode = 'schema_plan_mismatch';
        } elseif (! $prevCanRead) {
            $reasonCode = 'incompatible_n_minus_1_reader';
        } elseif (! $prevCanWrite) {
            $reasonCode = 'incompatible_n_minus_1_writer';
        } elseif (! $targetCanRead || ! $targetCanWrite) {
            $reasonCode = 'incompatible_target_schema_range';
        } else {
            foreach ($intent->requiredCompatibilityChecks as $checkName) {
                if (($checks[$checkName] ?? false) !== true) {
                    $reasonCode = 'failed_check_'.$checkName;
                    break;
                }
            }
        }

        return new CompatibilityReport(
            compatible: $reasonCode === 'compatible',
            reasonCode: $reasonCode,
            previousReleaseId: $prevManifest->releaseId,
            targetReleaseId: $targetManifest->releaseId,
            targetSchemaVersion: $schemaVer,
            previousReadRange: $prevManifest->readRange,
            previousWriteRange: $prevManifest->writeRange,
            targetReadRange: $targetManifest->readRange,
            targetWriteRange: $targetManifest->writeRange,
            checks: $checks,
            schemaPlanDigest: $targetManifest->schemaPlanDigest,
            previousTreeDigest: $prevTree,
            targetTreeDigest: $targetTree,
            previousManifestDigest: $prevManifest->envelopeDigest,
            targetManifestDigest: $targetManifest->envelopeDigest,
            previousSequence: $prevManifest->sequence,
            targetSequence: $targetManifest->sequence,
            targetBaseReleaseId: $targetManifest->baseReleaseId,
            targetBaseManifestDigest: $targetManifest->baseManifestDigest,
        );
    }

    private function verifyManifest(
        EnvelopeVerifier $envVerifier,
        ReleaseVerifier $relVerifier,
        string $manifestPath,
        ?string $baseManifestPath,
        string $expectedReleaseId,
        ReleaseIntent $intent,
        bool $offlineLocalCopy,
    ): VerifiedManifest {
        if (! is_file($manifestPath) || is_link($manifestPath)) {
            throw new ReleaseException('compatibility', 'manifest_missing', "Release manifest file missing for {$expectedReleaseId}.");
        }
        $raw = (string) file_get_contents($manifestPath);
        try {
            $meta = CanonicalJson::decodeStrict($raw);
            $kid = is_array($meta) && is_string($meta['kid'] ?? null) ? $meta['kid'] : '';
            $key = $intent->trustRoots->findKey($kid);
            $purpose = ($key instanceof TrustKey && $key->role === 'studio_release')
                ? VerificationPurpose::StudioRelease
                : VerificationPurpose::Release;

            $baseBytes = ($baseManifestPath !== null && is_file($baseManifestPath) && ! is_link($baseManifestPath))
                ? (string) file_get_contents($baseManifestPath)
                : null;

            $payload = $envVerifier->verify($raw, $purpose);

            return $relVerifier->verify($payload, new ReleaseExpectation(
                product: $intent->product,
                profile: $intent->profile,
                platform: $intent->platform,
                now: $intent->now,
                allowStudio: $purpose === VerificationPurpose::StudioRelease,
                allowedStudioIssuers: $intent->trustRoots->allowedStudioIssuers,
                grantedReleases: null,
                baseManifestEnvelopeBytes: $baseBytes,
                offlineLocalCopy: $offlineLocalCopy,
                desiredRelease: $expectedReleaseId,
            ));
        } catch (TrustException $e) {
            throw new ReleaseException('compatibility', $e->errorCode, $e->getMessage(), ['releaseId' => $expectedReleaseId], $e);
        }
    }

    private function verifyTree(string $treeDir, VerifiedManifest $manifest, string $label): string
    {
        $real = realpath($treeDir);
        if ($real === false || ! is_dir($real)) {
            throw new ReleaseException('compatibility', $label.'_tree_missing', "Release tree directory missing for {$manifest->releaseId}.");
        }
        try {
            $verified = $this->stagingTree->verifyExistingTree(
                attemptDir: dirname($real),
                treeDir: $real,
                manifest: $manifest,
                expectedInventory: null,
                requireRunnableProduct: true,
            );

            return $verified->treeDigest;
        } catch (BootstrapException $e) {
            throw new ReleaseException('compatibility', $e->errorCode, $e->getMessage(), ['releaseId' => $manifest->releaseId], $e);
        }
    }
}
