<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Release;

use FlexCMS\Delivery\Bootstrap\Data\LockHandle;
use FlexCMS\Delivery\Bootstrap\ReleaseLock;
use FlexCMS\Delivery\Release\Data\PointerState;

final readonly class CurrentPointer
{
    public function __construct(
        private ReleaseLock $releaseLock = new ReleaseLock,
    ) {}

    public function inspect(string $currentLink): PointerState
    {
        if (! is_link($currentLink)) {
            return new PointerState(
                currentLink: $currentLink,
                targetPath: '',
                releaseId: '',
                exists: false,
                deviceId: 0,
            );
        }

        $rawTarget = readlink($currentLink);
        if ($rawTarget === false) {
            throw new ReleaseException('pointer', 'current_pointer_unreadable', 'Unable to read current symlink.');
        }

        $realTarget = realpath($rawTarget);
        $resolved = $realTarget !== false ? $realTarget : $rawTarget;
        $st = @stat($resolved);
        $deviceId = is_array($st) ? $st['dev'] : 0;

        return new PointerState(
            currentLink: $currentLink,
            targetPath: $resolved,
            releaseId: basename($resolved),
            exists: is_dir($resolved),
            deviceId: $deviceId,
        );
    }

    public function switchTo(
        string $targetTreeDir,
        string $targetReleaseId,
        PointerState $expected,
        LockHandle $lock,
    ): PointerState {
        $this->releaseLock->verify($lock);

        $actual = $this->inspect($expected->currentLink);
        $expectedReal = realpath($expected->targetPath);
        $expectedTarget = $expectedReal !== false ? $expectedReal : $expected->targetPath;
        if (! $actual->exists || $actual->targetPath !== $expectedTarget) {
            throw new ReleaseException(
                'pointer',
                'unexpected_current_target',
                'Current symlink changed concurrently; refusing automatic switch.',
                ['expected' => $expectedTarget, 'actual' => $actual->targetPath],
            );
        }

        $targetReal = realpath($targetTreeDir);
        if ($targetReal === false || ! is_dir($targetReal)) {
            throw new ReleaseException('pointer', 'target_tree_missing', "Target release directory {$targetTreeDir} does not exist.");
        }

        $parentDir = dirname($expected->currentLink);
        $stParent = @stat($parentDir);
        $stTarget = @stat($targetReal);
        if (! is_array($stParent) || ! is_array($stTarget) || $stParent['dev'] !== $stTarget['dev']) {
            throw new ReleaseException('pointer', 'cross_filesystem_paths', 'Current link parent and target release must be on the same filesystem.');
        }

        $pid = getmypid();
        $tmpLink = $parentDir.'/.current.release.'.($pid !== false ? $pid : 0).'.'.bin2hex(random_bytes(6));
        if (! @symlink($targetReal, $tmpLink)) {
            throw new ReleaseException('pointer', 'symlink_create_failed', 'Unable to create temporary release symlink.');
        }
        if (! @rename($tmpLink, $expected->currentLink)) {
            @unlink($tmpLink);
            throw new ReleaseException('pointer', 'symlink_rename_failed', 'Atomic release symlink swap failed.');
        }

        $confirmed = $this->inspect($expected->currentLink);
        if ($confirmed->targetPath !== $targetReal) {
            throw new ReleaseException('pointer', 'pointer_confirm_mismatch', 'Confirmed symlink does not match target release.');
        }

        return new PointerState(
            currentLink: $expected->currentLink,
            targetPath: $targetReal,
            releaseId: $targetReleaseId,
            exists: true,
            deviceId: $stTarget['dev'],
        );
    }
}
