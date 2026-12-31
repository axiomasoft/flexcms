<?php

declare(strict_types=1);

namespace Flex\Foundation\Storage\Laravel;

use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Storage\Internal\ScopedFilesystem;
use Illuminate\Contracts\Filesystem\Filesystem;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Builds the filesystem view pinned to the captured account and storage root. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ScopedFilesystemFactory
{
    public static function create(
        Filesystem $filesystem,
        TenantContextResolver $contexts,
        string $accountId,
        string $root,
        bool $localPaths = true,
    ): Filesystem {
        return new ScopedFilesystem(filesystem: $filesystem, contexts: $contexts, accountId: $accountId, root: $root, localPaths: $localPaths);
    }
}
