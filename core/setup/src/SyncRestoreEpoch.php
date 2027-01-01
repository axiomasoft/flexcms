<?php

declare(strict_types=1);

namespace Flex\Setup;

use Closure;
use Flex\Trust\Clients\PrivateState;

/** Standalone recovery and the booted application publish the same durable epoch. */
final readonly class SyncRestoreEpoch
{
    /** @param (Closure(string): void)|null $refreshApplication */
    public function __construct(private ?Closure $refreshApplication = null) {}

    public function handle(string $restoreEpoch, ?string $privateDir = null): void
    {
        InstallFailure::check(preg_match('/\A[0-9a-f]{64}\z/D', $restoreEpoch) === 1, 'restore_epoch');

        if ($privateDir !== null) {
            InstallFailure::check(is_dir($privateDir), 'private_dir');
            $path = rtrim($privateDir, '/').'/'.Host::RESTORE_EPOCH_FILE;
            (new PrivateState)->atomicWriteAndVerify($path, $restoreEpoch."\n", 0600);
        }

        // A failed filesystem update must leave the running process on the previous epoch.
        InstallFailure::check(putenv('FLEXCMS_RESTORE_EPOCH='.$restoreEpoch), 'restore_epoch');
        if ($this->refreshApplication instanceof Closure) {
            ($this->refreshApplication)($restoreEpoch);
        }
    }
}
