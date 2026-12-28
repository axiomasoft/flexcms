<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Release;

use DateTimeImmutable;
use FlexCMS\Delivery\Bootstrap\Data\VerifiedFallback;
use FlexCMS\Delivery\Bootstrap\EmergencySwitch;
use FlexCMS\Delivery\Release\Data\CompatibilityReport;
use FlexCMS\Delivery\Release\Data\PointerState;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\Data\TrustRoots;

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

        $pid = getmypid();
        $tmp = $proofPath.'.tmp.'.($pid !== false ? $pid : 0).'.'.bin2hex(random_bytes(4));
        $fp = fopen($tmp, 'wb');
        if ($fp === false) {
            throw new ReleaseException('plan_fallback', 'proof_write_failed', 'Unable to open fallback proof temp file.');
        }
        fwrite($fp, $proofPayload);
        fflush($fp);
        fsync($fp);
        fclose($fp);
        chmod($tmp, 0600);
        if (! rename($tmp, $proofPath)) {
            @unlink($tmp);
            throw new ReleaseException('plan_fallback', 'proof_rename_failed', 'Unable to atomically persist fallback proof.');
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
