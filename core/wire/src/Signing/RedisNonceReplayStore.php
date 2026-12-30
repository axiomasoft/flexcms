<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Signing;

use Redis;
use RuntimeException;

final readonly class RedisNonceReplayStore implements NonceReplayStoreInterface
{
    public function __construct(
        private Redis $redis,
        private string $keyPrefix = 'wire:nonce:v1',
    ) {}

    public function claimOnce(string $namespace, string $nonce, int $ttlMs): bool
    {
        if ($ttlMs < 1) {
            throw new RuntimeException('Nonce TTL must be positive.');
        }

        $this->redis->clearLastError();
        $key = $this->keyPrefix.':'.$namespace.':'.$nonce;
        $result = $this->redis->set($key, '1', ['NX', 'PX' => $ttlMs]);

        if ($result === true) {
            return true;
        }
        if ($result === false) {
            $err = $this->redis->getLastError();
            if (is_string($err) && $err !== '') {
                $this->redis->clearLastError();
                throw new RuntimeException('Redis nonce replay store error: '.$err);
            }

            return false;
        }

        throw new RuntimeException('Unexpected Redis response while claiming Wire nonce.');
    }
}
