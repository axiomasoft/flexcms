<?php

declare(strict_types=1);

namespace Flex\System\Release;

use DateTimeImmutable;
use Flex\Bootstrapper\Data\VerifiedFallback;
use Flex\Bootstrapper\EmergencySwitch;
use Flex\Kernel\Support\AtomicFile;
use Flex\System\Release\Data\CompatibilityReport;
use Flex\System\Release\Data\PointerState;
use Flex\Trust\Verify\CanonicalJson;
use Flex\Trust\Verify\Data\TrustRoots;
use RuntimeException;

final readonly class PlanFallback
{
    /**
     * Persists a verified compatibility proof outside the release tree BEFORE switching `current`,
     * and returns a cryptographically verified `VerifiedFallback` consumable by autonomous `EmergencySwitch::restore`.
     */
    public function prepare(
        CompatibilityReport $compat,
        PointerState $currentPointer,
        string $previousManifestPath,
        ?string $previousBaseManifestPath,
        string $expectedTargetAfterSwitch,
        string $fallbackDir,
        TrustRoots $trustRoots,
        bool $writeBarrierVerified,
        ?DateTimeImmutable $now = null,
    ): VerifiedFallback {
        if (! $compat->compatible) {
            throw new ReleaseException(
                'plan_fallback',
                $compat->reasonCode,
                'Cannot prepare fallback proof for incompatible schema/release.',
            );
        }

        if (! is_dir($fallbackDir)) {
            mkdir($fallbackDir, 0700, true);
        }

        $proofPath = rtrim($fallbackDir, '/').'/compatibility-'.$compat->previousReleaseId.'-to-'.$compat->targetReleaseId.'.json';
        $proofPayload = CanonicalJson::encode([
            'targetRelease' => $compat->previousReleaseId,
            'manifestDigest' => $compat->previousManifestDigest,
            'treeDigest' => $compat->previousTreeDigest,
            'compatibleSchemaVersion' => $compat->targetSchemaVersion,
            'writeBarrierVerified' => $writeBarrierVerified,
        ])."\n";

        try {
            AtomicFile::write(
                path: $proofPath,
                contents: $proofPayload,
                fileMode: 0600,
                dirMode: 0700,
            );
        } catch (RuntimeException $e) {
            throw new ReleaseException('plan_fallback', 'proof_write_failed', 'Unable to atomically persist fallback proof.', [], $e);
        }

        $switch = new EmergencySwitch(trustRoots: $trustRoots);

        return $switch->prepareFallback(
            currentLink: $currentPointer->currentLink,
            previousReleaseDir: $currentPointer->targetPath,
            previousManifestPath: $previousManifestPath,
            compatibilityProofPath: $proofPath,
            expectedCurrentTarget: $expectedTargetAfterSwitch,
            baseManifestPath: $previousBaseManifestPath,
            now: $now,
        );
    }
}
