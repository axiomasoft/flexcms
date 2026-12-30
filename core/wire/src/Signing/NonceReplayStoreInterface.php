<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Signing;

interface NonceReplayStoreInterface
{
    /**
     * Atomically records a Wire nonce for $ttlMs milliseconds.
     *
     * @return bool true if the nonce is fresh and newly claimed; false if already seen (replay).
     */
    public function claimOnce(string $namespace, string $nonce, int $ttlMs): bool;
}
