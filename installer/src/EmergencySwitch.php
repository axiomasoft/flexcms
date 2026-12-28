<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Delivery\Bootstrap\Data\LockHandle;
use FlexCMS\Delivery\Bootstrap\Data\PointerResult;
use FlexCMS\Delivery\Bootstrap\Data\VerifiedFallback;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\Data\ReleaseExpectation;
use FlexCMS\Delivery\Trust\Data\TrustKey;
use FlexCMS\Delivery\Trust\Data\TrustRoots;
use FlexCMS\Delivery\Trust\Data\VerificationPurpose;
use FlexCMS\Delivery\Trust\EnvelopeVerifier;
use FlexCMS\Delivery\Trust\ReleaseVerifier;
use FlexCMS\Delivery\Trust\TrustException;

final readonly class EmergencySwitch
{
    public function __construct(
        private ReleaseLock $releaseLock = new ReleaseLock,
        private ?TrustRoots $trustRoots = null,
        private StagingTree $stagingTree = new StagingTree,
    ) {}

    /**
     * Constructs a VerifiedFallback exclusively from real persisted release evidence
     * (signed previous manifest, compatibility proof document, and verified tree directory).
     */
    public function prepareFallback(
        string $currentLink,
        string $previousReleaseDir,
        string $previousManifestPath,
        string $compatibilityProofPath,
        string $expectedCurrentTarget,
        ?string $baseManifestPath = null,
        ?DateTimeImmutable $now = null,
    ): VerifiedFallback {
        if (! is_file($previousManifestPath) || is_link($previousManifestPath)) {
            throw new BootstrapException(
                'emergency_switch',
                'fallback_manifest_missing',
                'Signed previous release manifest file is missing; pointer unchanged.',
                'restore_verified_release_evidence',
            );
        }
        if (! is_file($compatibilityProofPath) || is_link($compatibilityProofPath)) {
            throw new BootstrapException(
                'emergency_switch',
                'incomplete_fallback_proof',
                'Saved schema compatibility proof file is missing; pointer unchanged.',
                'generate_complete_fallback_proof_before_switching',
            );
        }

        $manifestRaw = (string) file_get_contents($previousManifestPath);
        $proofRaw = (string) file_get_contents($compatibilityProofPath);
        $proofData = $this->parseCompatibilityProof($proofRaw);

        $manifestDigest = CanonicalJson::sha256($manifestRaw);
        $compatDigest = CanonicalJson::sha256($proofRaw);

        $releaseId = $proofData['targetRelease'];
        $treeDigest = $proofData['treeDigest'];

        // Pre-verify signed manifest + compatibility proof + real tree before returning VerifiedFallback
        $fallback = new VerifiedFallback(
            currentLink: $currentLink,
            previousReleaseDir: $previousReleaseDir,
            previousReleaseId: $releaseId,
            previousManifestDigest: $manifestDigest,
            expectedCurrentTarget: $expectedCurrentTarget,
            schemaCompatibilityDigest: $compatDigest,
            writeBarrierVerified: $proofData['writeBarrierVerified'],
            previousManifestPath: $previousManifestPath,
            compatibilityProofPath: $compatibilityProofPath,
            previousTreeDigest: $treeDigest,
        );

        $this->verifyEvidence($fallback, $baseManifestPath, $now);

        return $fallback;
    }

    public function restore(
        VerifiedFallback $fallback,
        LockHandle $lock,
        ?string $baseManifestPath = null,
        ?DateTimeImmutable $now = null,
    ): PointerResult {
        $this->releaseLock->verify($lock);

        if (! $fallback->writeBarrierVerified
            || ! CanonicalJson::isLowerHex($fallback->previousManifestDigest, 64)
            || ! CanonicalJson::isLowerHex($fallback->schemaCompatibilityDigest, 64)
            || $fallback->previousReleaseId === '') {
            throw new BootstrapException(
                'emergency_switch',
                'incomplete_fallback_proof',
                'Fallback compatibility proof or write barrier verification is incomplete; pointer unchanged.',
                'generate_complete_fallback_proof_before_switching',
            );
        }

        // STRICT real evidence verification (T05-R1-13): manifest file, compatibility proof, and real tree MUST match!
        $this->verifyEvidence($fallback, $baseManifestPath, $now);

        $prevDir = realpath($fallback->previousReleaseDir);
        if ($prevDir === false || ! is_dir($prevDir)) {
            throw new BootstrapException(
                'emergency_switch',
                'fallback_target_missing',
                'Previous verified release directory does not exist.',
                'verify_releases_directory',
            );
        }

        if (! is_link($fallback->currentLink)) {
            throw new BootstrapException(
                'emergency_switch',
                'current_pointer_missing',
                'Current release symlink does not exist.',
                'inspect_current_pointer',
            );
        }

        $actualCurrent = readlink($fallback->currentLink);
        if ($actualCurrent === false) {
            throw new BootstrapException('emergency_switch', 'current_pointer_unreadable', 'Unable to read current symlink.', 'inspect_current_pointer');
        }

        $expectedReal = realpath($fallback->expectedCurrentTarget);
        $expectedTarget = $expectedReal !== false ? $expectedReal : $fallback->expectedCurrentTarget;
        $actualReal = realpath($actualCurrent);
        $actualResolved = $actualReal !== false ? $actualReal : $actualCurrent;
        if ($actualResolved !== $expectedTarget) {
            throw new BootstrapException(
                'emergency_switch',
                'unexpected_current_target',
                'Actual current pointer does not match expected target; concurrent modification suspected.',
                'inspect_current_pointer_manually',
            );
        }

        // Verify same filesystem for atomic symlink rename
        $linkParent = dirname($fallback->currentLink);
        $stParent = @stat($linkParent);
        $stPrev = @stat($prevDir);
        if (! is_array($stParent) || ! is_array($stPrev) || $stParent['dev'] !== $stPrev['dev']) {
            throw new BootstrapException('emergency_switch', 'cross_filesystem_paths', 'Fallback release and current link must be on the same filesystem.', 'align_mount_points');
        }

        $pid = getmypid();
        $tmpLink = $linkParent.'/.current.switch.'.($pid !== false ? $pid : 0).'.'.bin2hex(random_bytes(6));
        if (! @symlink($prevDir, $tmpLink)) {
            throw new BootstrapException('emergency_switch', 'symlink_create_failed', 'Unable to create temporary switch symlink.', 'check_permissions');
        }
        if (! @rename($tmpLink, $fallback->currentLink)) {
            @unlink($tmpLink);
            throw new BootstrapException('emergency_switch', 'symlink_rename_failed', 'Atomic symlink replacement failed.', 'check_filesystem');
        }

        $confirmed = readlink($fallback->currentLink);
        if ($confirmed !== $prevDir) {
            throw new BootstrapException('emergency_switch', 'pointer_confirm_mismatch', 'Post-switch readlink confirmation failed.', 'inspect_current_pointer');
        }

        return new PointerResult(
            switched: true,
            currentLink: $fallback->currentLink,
            previousTarget: $actualCurrent,
            newTarget: $confirmed,
            releaseId: $fallback->previousReleaseId,
        );
    }

    private function verifyEvidence(
        VerifiedFallback $fallback,
        ?string $baseManifestPath = null,
        ?DateTimeImmutable $now = null,
    ): void {
        if ($fallback->previousManifestPath === null || ! is_file($fallback->previousManifestPath) || is_link($fallback->previousManifestPath)) {
            throw new BootstrapException(
                'emergency_switch',
                'fallback_manifest_missing',
                'Signed previous release manifest evidence is required and must exist on disk; pointer unchanged.',
                'restore_verified_release_evidence',
            );
        }
        if ($fallback->compatibilityProofPath === null || ! is_file($fallback->compatibilityProofPath) || is_link($fallback->compatibilityProofPath)) {
            throw new BootstrapException(
                'emergency_switch',
                'incomplete_fallback_proof',
                'Saved compatibility proof file is required and must exist on disk; pointer unchanged.',
                'generate_complete_fallback_proof_before_switching',
            );
        }

        $manifestRaw = (string) file_get_contents($fallback->previousManifestPath);
        if (! hash_equals($fallback->previousManifestDigest, CanonicalJson::sha256($manifestRaw))) {
            throw new BootstrapException(
                'emergency_switch',
                'fallback_manifest_mismatch',
                'Saved previous release manifest digest does not match expected previousManifestDigest.',
                'inspect_verified_manifest',
            );
        }

        $proofRaw = (string) file_get_contents($fallback->compatibilityProofPath);
        if (! hash_equals($fallback->schemaCompatibilityDigest, CanonicalJson::sha256($proofRaw))) {
            throw new BootstrapException(
                'emergency_switch',
                'incomplete_fallback_proof',
                'Saved compatibility proof file digest does not match expected schemaCompatibilityDigest.',
                'generate_complete_fallback_proof_before_switching',
            );
        }

        $proofData = $this->parseCompatibilityProof($proofRaw);
        if ($proofData['targetRelease'] !== $fallback->previousReleaseId
            || ! hash_equals($proofData['manifestDigest'], $fallback->previousManifestDigest)
            || ! $proofData['writeBarrierVerified']) {
            throw new BootstrapException(
                'emergency_switch',
                'incomplete_fallback_proof',
                'Compatibility proof fields do not match target fallback release or write barrier is unverified.',
                'generate_complete_fallback_proof_before_switching',
            );
        }

        if ($fallback->previousTreeDigest !== null && ! hash_equals($proofData['treeDigest'], $fallback->previousTreeDigest)) {
            throw new BootstrapException(
                'emergency_switch',
                'fallback_tree_mismatch',
                'Fallback treeDigest disagrees with compatibility proof.',
                'verify_previous_release_tree',
            );
        }

        // Verify signed manifest envelope & real previous release tree when TrustRoots are provided
        if (! $this->trustRoots instanceof TrustRoots) {
            throw new BootstrapException(
                'emergency_switch',
                'fallback_trust_roots_missing',
                'TrustRoots are required to cryptographically verify fallback release manifest.',
                'provide_trust_roots',
            );
        }

        $envVerifier = new EnvelopeVerifier($this->trustRoots);
        $relVerifier = new ReleaseVerifier($envVerifier);
        $meta = CanonicalJson::decodeStrict($manifestRaw);
        $kid = is_array($meta) && is_string($meta['kid'] ?? null) ? $meta['kid'] : '';
        $key = $this->trustRoots->findKey($kid);
        $purpose = ($key instanceof TrustKey && $key->role === 'studio_release')
            ? VerificationPurpose::StudioRelease
            : VerificationPurpose::Release;

        $baseBytes = ($baseManifestPath !== null && is_file($baseManifestPath))
            ? (string) file_get_contents($baseManifestPath)
            : null;

        try {
            $payload = $envVerifier->verify($manifestRaw, $purpose);
            $verifiedManifest = $relVerifier->verify($payload, new ReleaseExpectation(
                product: (string) ($payload->data['product'] ?? ''),
                profile: (string) ($payload->data['profile'] ?? ''),
                platform: [
                    'php' => '8.5',
                    'laravel' => 13,
                    'postgresql' => 17,
                    'os' => 'linux',
                    'architecture' => php_uname('m'),
                ],
                now: $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')),
                allowStudio: $purpose === VerificationPurpose::StudioRelease,
                allowedStudioIssuers: $this->trustRoots->allowedStudioIssuers,
                grantedReleases: null,
                baseManifestEnvelopeBytes: $baseBytes,
                offlineLocalCopy: true,
                desiredRelease: $fallback->previousReleaseId,
            ));
        } catch (TrustException $e) {
            throw new BootstrapException(
                'emergency_switch',
                'fallback_manifest_invalid',
                'Fallback release manifest cryptographic verification failed: '.$e->getMessage(),
                'restore_verified_release_evidence',
                [],
                $e,
            );
        }

        // Check compatibleSchemaVersion lies within verified manifest readRange & writeRange
        $schemaVer = $proofData['compatibleSchemaVersion'];
        if ($schemaVer < $verifiedManifest->readRange[0] || $schemaVer > $verifiedManifest->readRange[1]
            || $schemaVer < $verifiedManifest->writeRange[0] || $schemaVer > $verifiedManifest->writeRange[1]) {
            throw new BootstrapException(
                'emergency_switch',
                'incompatible_fallback_schema',
                "Schema version {$schemaVer} is outside verified fallback release read/write compatibility ranges.",
                'do_not_switch_incompatible_schema',
            );
        }

        // Re-verify actual directory contents & treeDigest of the previous release tree!
        $prevDir = realpath($fallback->previousReleaseDir);
        if ($prevDir === false || ! is_dir($prevDir)) {
            throw new BootstrapException(
                'emergency_switch',
                'fallback_target_missing',
                'Previous verified release directory does not exist.',
                'verify_releases_directory',
            );
        }

        $this->stagingTree->verifyExistingTree(
            attemptDir: dirname($prevDir),
            treeDir: $prevDir,
            manifest: $verifiedManifest,
            expectedInventory: null,
            requireRunnableProduct: true,
            expectedTreeDigest: $proofData['treeDigest'],
        );
    }

    /**
     * @return array{targetRelease: string, manifestDigest: string, treeDigest: string, compatibleSchemaVersion: int, writeBarrierVerified: bool}
     */
    private function parseCompatibilityProof(string $raw): array
    {
        try {
            $parsed = CanonicalJson::decodeStrictWithShape($raw);
        } catch (TrustException $e) {
            throw new BootstrapException('emergency_switch', 'incomplete_fallback_proof', 'Compatibility proof JSON is invalid.', 'generate_complete_fallback_proof_before_switching', [], $e);
        }
        $data = $parsed['value'];
        if (! CanonicalJson::isJsonObject($data, $parsed['types'], '')) {
            throw new BootstrapException('emergency_switch', 'incomplete_fallback_proof', 'Compatibility proof must be a JSON object.', 'generate_complete_fallback_proof_before_switching');
        }
        if (! isset($data['targetRelease'], $data['manifestDigest'], $data['treeDigest'], $data['compatibleSchemaVersion'], $data['writeBarrierVerified'])
            || ! is_string($data['targetRelease']) || $data['targetRelease'] === ''
            || ! is_string($data['manifestDigest']) || ! CanonicalJson::isLowerHex($data['manifestDigest'], 64)
            || ! is_string($data['treeDigest']) || ! CanonicalJson::isLowerHex($data['treeDigest'], 64)
            || ! is_int($data['compatibleSchemaVersion']) || $data['compatibleSchemaVersion'] < 1
            || ! is_bool($data['writeBarrierVerified'])) {
            throw new BootstrapException('emergency_switch', 'incomplete_fallback_proof', 'Compatibility proof lacks required verified fields.', 'generate_complete_fallback_proof_before_switching');
        }

        return [
            'targetRelease' => $data['targetRelease'],
            'manifestDigest' => $data['manifestDigest'],
            'treeDigest' => $data['treeDigest'],
            'compatibleSchemaVersion' => $data['compatibleSchemaVersion'],
            'writeBarrierVerified' => $data['writeBarrierVerified'],
        ];
    }
}
