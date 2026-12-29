<?php

declare(strict_types=1);

namespace Chatom\Storage\Contracts;

use Illuminate\Http\UploadedFile;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Stores stored binaries behind an abstraction (Flysystem, S3, Null). Only
 * the returned url/locator is persisted by the domain; the bytes stay here.
 *
 * {@see delete()} and {@see temporaryUrl()} receive the persisted locator: the
 * key given to {@see AddressableStorageDriver::storeAt()}, or the value returned
 * by {@see store()}. An implementation must accept the locator it persisted.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface StorageDriver
{
    public function store(UploadedFile $file, string $path): string;

    public function delete(string $url): bool;

    public function temporaryUrl(string $url, int $ttlSeconds = 3600): string;
}
