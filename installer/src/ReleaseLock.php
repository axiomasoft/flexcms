<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap;

use FlexCMS\Delivery\Bootstrap\Data\InstallLocation;
use FlexCMS\Delivery\Bootstrap\Data\LockHandle;
use FlexCMS\Delivery\Trust\CanonicalJson;

final readonly class ReleaseLock
{
    public function acquire(InstallLocation $location, string $operationId = ''): LockHandle
    {
        $this->ensurePrivateDir($location->privateDir);
        $lockPath = $location->lockPath();

        if (is_link($lockPath)) {
            throw new BootstrapException(
                'lock',
                'lock_symlink_forbidden',
                'Installation lock path must not be a symlink.',
                'inspect_private_directory',
            );
        }

        $fp = @fopen($lockPath, 'c+');
        if ($fp === false) {
            throw new BootstrapException(
                'lock',
                'lock_open_failed',
                'Unable to open installation lock file.',
                'check_private_dir_permissions',
            );
        }

        @chmod($lockPath, 0600);

        if (! flock($fp, LOCK_EX | LOCK_NB)) {
            fclose($fp);
            throw new BootstrapException(
                'lock',
                'lock_busy',
                'Another installation or release operation currently holds the exclusive lock.',
                'wait_for_active_operation_and_retry',
            );
        }

        $pidRaw = getmypid();
        $pid = $pidRaw !== false ? $pidRaw : 0;
        $token = bin2hex(random_bytes(16));
        $meta = CanonicalJson::encode([
            'operationId' => $operationId,
            'pid' => $pid,
            'token' => $token,
            'acquiredAt' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, $meta."\n");
        fflush($fp);
        if (function_exists('fsync')) {
            @fsync($fp);
        }

        return new LockHandle(
            lockPath: $lockPath,
            operationId: $operationId,
            pid: $pid,
            token: $token,
            stream: $fp,
        );
    }

    public function verify(LockHandle $handle): void
    {
        if (! $handle->isHeld()) {
            throw new BootstrapException(
                'lock',
                'lock_lost',
                'Exclusive installation lock is no longer held.',
                'restart_installation_under_lock',
            );
        }
        $raw = @file_get_contents($handle->lockPath);
        if ($raw === false || trim($raw) === '') {
            throw new BootstrapException('lock', 'lock_lost', 'Lock metadata file is missing or unreadable.', 'restart_installation_under_lock');
        }
        $data = CanonicalJson::decodeStrict(trim($raw));
        if (! is_array($data) || ($data['token'] ?? null) !== $handle->token || ($data['pid'] ?? null) !== $handle->pid) {
            throw new BootstrapException('lock', 'lock_ownership_mismatch', 'Lock metadata does not match active lock holder.', 'abort_and_inspect_processes');
        }
    }

    public function release(LockHandle $handle): void
    {
        $fp = $handle->stream();
        if ($fp !== null) {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
        $handle->markReleased();
    }

    private function ensurePrivateDir(string $dir): void
    {
        if (! is_dir($dir)) {
            if (! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                throw new BootstrapException('lock', 'private_dir_create_failed', 'Unable to create private state directory.', 'check_directory_permissions');
            }
        }
        @chmod($dir, 0700);
    }
}
