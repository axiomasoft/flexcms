<?php

declare(strict_types=1);

namespace Chatom\Storage\Internal\Drivers;

use Chatom\Storage\Contracts\StorageDriver;
use Chatom\Storage\Exceptions\StorageDriverUnavailableException;
use Illuminate\Http\UploadedFile;
use Packman\Attributes\Internal;

/**
 * Fail-fast placeholder for the storage layer. Persisting a fake locator
 * would lie about bytes that were never written, so {@see store()} throws
 * instead of returning a phantom url. Removal is idempotent (nothing to delete)
 * and {@see temporaryUrl()} is an identity pass-through so a previously stored
 * locator stays addressable even when binaries are unavailable.
 */
#[Internal]
final class NullStorageDriver implements StorageDriver
{
    public function store(UploadedFile $file, string $path): string
    {
        throw StorageDriverUnavailableException::forMessage(
            'Cannot store payload: chatom storage driver is [null]. '
            .'Configure a real driver (e.g. flysystem) via chatom.drivers.storage.',
        );
    }

    public function delete(string $url): bool
    {
        return false;
    }

    public function temporaryUrl(string $url, int $ttlSeconds = 3600): string
    {
        return $url;
    }
}
