<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Signing;

use Closure;
use InvalidArgumentException;
use RuntimeException;

final class InMemoryRingNonceStore implements NonceReplayStoreInterface
{
    /** @var array<string, int> key => expiresAtNs */
    private array $seen = [];

    /** @var Closure(): int */
    private readonly Closure $nowNs;

    /** @param (Closure(): int)|null $nowNs */
    public function __construct(
        private readonly int $maxEntries = 16_384,
        ?Closure $nowNs = null,
    ) {
        if ($maxEntries < 1) {
            throw new InvalidArgumentException('Nonce ring capacity must be positive.');
        }
        $this->nowNs = $nowNs ?? static fn (): int => (int) hrtime(true);
    }

    public function claimOnce(string $namespace, string $nonce, int $ttlMs): bool
    {
        if ($ttlMs < 1) {
            throw new RuntimeException('Nonce TTL must be positive.');
        }

        $now = ($this->nowNs)();
        $key = $namespace.':'.$nonce;

        if (isset($this->seen[$key])) {
            if ($this->seen[$key] > $now) {
                return false;
            }
            unset($this->seen[$key]);
        }

        foreach ($this->seen as $k => $exp) {
            if ($exp <= $now) {
                unset($this->seen[$k]);
            } else {
                break;
            }
        }

        if (count($this->seen) >= $this->maxEntries) {
            foreach ($this->seen as $k => $exp) {
                if ($exp <= $now) {
                    unset($this->seen[$k]);
                }
            }
        }

        if (count($this->seen) >= $this->maxEntries) {
            throw new RuntimeException('In-memory nonce replay ring capacity exhausted.');
        }

        $this->seen[$key] = $now + $ttlMs * 1_000_000;

        return true;
    }
}
