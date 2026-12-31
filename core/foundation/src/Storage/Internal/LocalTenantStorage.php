<?php

declare(strict_types=1);

namespace Flex\Foundation\Storage\Internal;

use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Storage\Contracts\TenantStorage;
use Flex\Foundation\Storage\Data\ExportArchiveRef;
use Flex\Foundation\Storage\Data\StorageCapabilities;
use Flex\Foundation\Storage\Exceptions\StorageCapabilityUnavailable;
use Flex\Foundation\Storage\Exceptions\StorageOperationFailed;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemManager;
use Packman\Attributes\Internal;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

#[Internal]
final readonly class LocalTenantStorage implements TenantStorage
{
    public function __construct(private TenantContextResolver $contexts, private FilesystemManager $filesystems, private string $durableRoot, private string $ephemeralRoot) {}

    public function disk(): Filesystem
    {
        return $this->scopedDisk(root: $this->durableRoot);
    }

    public function ephemeralDisk(): Filesystem
    {
        return $this->scopedDisk(root: $this->ephemeralRoot);
    }

    public function capabilities(): StorageCapabilities
    {
        return new StorageCapabilities(usage: true, export: false);
    }

    public function usageBytes(): int
    {
        $this->scopedDisk(root: $this->durableRoot)->path('');
        $path = $this->tenantRoot(root: $this->durableRoot);

        if (! is_dir($path)) {
            return 0;
        }
        $size = 0;
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(directory: $path, flags: RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            assert($file instanceof SplFileInfo);

            if ($file->isLink()) {
                throw new StorageOperationFailed('Storage root contains a symbolic link.');
            }

            if ($file->isFile()) {
                $fileSize = $file->getSize();
                $size += $fileSize !== false ? $fileSize : 0;
            }
        }

        return $size;
    }

    public function exportArchive(): ExportArchiveRef
    {
        throw new StorageCapabilityUnavailable('Storage export is unavailable for the local driver.');
    }

    private function scopedDisk(string $root): ScopedFilesystem
    {
        $context = $this->contexts->current();

        return new ScopedFilesystem(
            filesystem: $this->filesystems->build(config: ['driver' => 'local', 'root' => $this->tenantRoot(root: $root, accountId: $context->account->id), 'visibility' => 'private', 'links' => 'disallow']),
            contexts: $this->contexts,
            accountId: $context->account->id,
            root: $this->tenantRoot(root: $root, accountId: $context->account->id),
        );
    }

    private function tenantRoot(string $root, ?string $accountId = null): string
    {
        $accountId ??= $this->contexts->current()->account->id;

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $accountId) !== 1) {
            throw new StorageOperationFailed('Tenant account identifier is invalid.');
        }

        return rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'tenants'.DIRECTORY_SEPARATOR.$accountId;
    }
}
