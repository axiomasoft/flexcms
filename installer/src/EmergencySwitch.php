<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap;

use FlexCMS\Delivery\Bootstrap\Data\LockHandle;
use FlexCMS\Delivery\Bootstrap\Data\PointerResult;
use FlexCMS\Delivery\Bootstrap\Data\VerifiedFallback;
use FlexCMS\Delivery\Trust\CanonicalJson;

final readonly class EmergencySwitch
{
    public function __construct(
        private ReleaseLock $releaseLock = new ReleaseLock(),
    ) {}

    public function restore(VerifiedFallback $fallback, LockHandle $lock): PointerResult
    {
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

        $expectedTarget = realpath($fallback->expectedCurrentTarget) ?: $fallback->expectedCurrentTarget;
        $actualResolved = realpath($actualCurrent) ?: $actualCurrent;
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
        if (! is_array($stParent) || ! is_array($stPrev) || ($stParent['dev'] ?? -1) !== ($stPrev['dev'] ?? -2)) {
            throw new BootstrapException('emergency_switch', 'cross_filesystem_paths', 'Fallback release and current link must be on the same filesystem.', 'align_mount_points');
        }

        $tmpLink = $linkParent.'/.current.switch.'.(getmypid() ?: 0).'.'.bin2hex(random_bytes(6));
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
}
