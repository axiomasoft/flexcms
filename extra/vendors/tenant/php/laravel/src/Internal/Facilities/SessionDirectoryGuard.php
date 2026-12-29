<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Facilities;

use Packman\Attributes\Internal;
use RuntimeException;
use Tenant\Laravel\Internal\Storage\StoragePaths;

/** @internal Ensures private, symlink-free, mode-0700 directories for file-backed tenant sessions. */
#[Internal]
final class SessionDirectoryGuard
{
    public static function ensurePrivateDirectory(string $root): void
    {
        // Reuse storage path/symlink refusal before creating any directory.
        StoragePaths::assertRoot($root);
        if (! is_dir($root) && ! mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new RuntimeException('session directory unavailable');
        }
        clearstatcache(true, $root);
        if (is_link($root)) {
            throw new RuntimeException('Storage roots must not contain symbolic links.');
        }
        $mode = fileperms($root);
        if ((! is_int($mode) || ($mode & 07777) !== 0700) && ! chmod($root, 0700)) {
            throw new RuntimeException('session directory permissions unavailable');
        }
        if (! is_writable($root)) {
            throw new RuntimeException('session directory not writable');
        }
    }
}
