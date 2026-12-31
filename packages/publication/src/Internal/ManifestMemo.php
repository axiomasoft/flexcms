<?php

declare(strict_types=1);

namespace Flex\Publication\Internal;

use Flex\Kernel\Support\BoundedCache;
use Flex\Publication\Data\Manifest;

/**
 * Bounded per-worker cache of verified, immutable release manifests (`pub_releases`).
 *
 * Intentionally NOT registered in WorkerStateRegistry: releases are immutable once written
 * and `pub_release_heads` is still re-read on every request, so caching manifests across
 * Octane cycles avoids repeated JSON decoding and full CanonicalJson SHA-256 recomputation
 * on page-cache hits without risking stale release pointers.
 */
final class ManifestMemo
{
    /** @var BoundedCache<string, Manifest> */
    private readonly BoundedCache $cache;

    public function __construct(int $maxEntries = 64)
    {
        $this->cache = new BoundedCache($maxEntries);
    }

    public function get(string $installationId, string $siteId, string $epochKey, int $releaseNo): ?Manifest
    {
        return $this->cache->get(self::key($installationId, $siteId, $epochKey, $releaseNo));
    }

    public function put(string $installationId, string $siteId, string $epochKey, int $releaseNo, Manifest $manifest): void
    {
        $this->cache->put(self::key($installationId, $siteId, $epochKey, $releaseNo), $manifest);
    }

    public function clear(): void
    {
        $this->cache->clear();
    }

    public function count(): int
    {
        return $this->cache->count();
    }

    private static function key(string $installationId, string $siteId, string $epochKey, int $releaseNo): string
    {
        return $installationId.'|'.$siteId.'|'.$epochKey.'|'.$releaseNo;
    }
}
