<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Contracts;

/**
 * Generation-keyed safe page cache (C4). Stores ONLY safe non-personal structure keyed by
 * [physicalScope, installationId, siteId, restoreEpoch, locale, channel, generation, releaseDigest, themeDigest, nodeId, representation, contractVersion].
 */
interface PageCache
{
    /** @return ?array<string, mixed> */
    public function get(string $key): ?array;

    /** @param array<string, mixed> $value */
    public function put(string $key, array $value): void;

    public function has(string $key): bool;

    /** @return list<string> */
    public function keys(): array;

    public function clear(): void;
}
