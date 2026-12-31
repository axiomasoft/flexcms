<?php

declare(strict_types=1);

namespace Flex\Content\Preview;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Flex\Kernel\Runtime\Resettable;
use Flex\Kernel\Support\BoundedCache;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Cache\Repository as CacheRepository;

/**
 * Cache-backed server store for short-lived preview tickets and opaque marker maps.
 * Persists across independent HTTP requests / Application instances via Laravel's cache store
 * (defaulting to the shared 'file' cache store when default is 'database'/'array') and enforces
 * atomic single-use redemption via cache locks / atomic add.
 * Never writes secrets or marker maps to public logs or unguarded external files.
 */
final class PreviewTicketStore implements Resettable
{
    private const string KEY_PREFIX = 'flexcms:content:preview:';

    public const int DEFAULT_MAX_MEMORY_TICKETS = 256;

    /** @var BoundedCache<string, array<string, mixed>> Fallback only when Laravel cache is not bound */
    private BoundedCache $tickets;

    /** @var Closure(): DateTimeImmutable */
    private Closure $clock;

    /**
     * @param  ?Closure(): DateTimeImmutable  $clock
     * @param  ?CacheRepository  $cache  Optional explicit Laravel cache repository (defaults to shared cache store)
     */
    public function __construct(
        ?Closure $clock = null,
        private readonly ?CacheRepository $cache = null,
        private readonly int $defaultTtlSeconds = 600,
        int $maxMemoryTickets = self::DEFAULT_MAX_MEMORY_TICKETS,
    ) {
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->tickets = new BoundedCache($maxMemoryTickets);
    }

    public function now(): DateTimeImmutable
    {
        return ($this->clock)();
    }

    /** @param Closure(): DateTimeImmutable $clock */
    public function setClock(Closure $clock): void
    {
        $this->clock = $clock;
    }

    /** @param array<string, mixed> $record */
    public function put(string $token, array $record, ?int $ttlSeconds = null): void
    {
        $ttl = max(1, $ttlSeconds ?? $this->defaultTtlSeconds);
        $repo = $this->resolveCache();
        if ($repo instanceof Repository) {
            $repo->put(self::KEY_PREFIX.'ticket:'.$token, $record, $ttl);

            return;
        }
        $this->tickets->put($token, $record);
    }

    /** @return ?array<string, mixed> */
    public function get(string $token): ?array
    {
        $repo = $this->resolveCache();
        if ($repo instanceof Repository) {
            $val = $repo->get(self::KEY_PREFIX.'ticket:'.$token);

            return is_array($val) ? $val : null;
        }

        return $this->tickets->get($token);
    }

    /**
     * Atomically marks a ticket as consumed for single-use HTML redemption.
     * Returns true ONLY for the first consumer across concurrent requests / separate App instances.
     */
    public function consumeOnce(string $token): bool
    {
        $repo = $this->resolveCache();
        if ($repo instanceof Repository) {
            $store = $repo->getStore();
            if ($store instanceof LockProvider) {
                return (bool) $store->lock(self::KEY_PREFIX.'lock:'.$token, 5)->block(5, function () use ($token, $repo): bool {
                    $record = $this->get($token);
                    if ($record === null || ($record['consumed'] ?? false) === true) {
                        return false;
                    }
                    $record['consumed'] = true;
                    $repo->put(self::KEY_PREFIX.'ticket:'.$token, $record, $this->defaultTtlSeconds);

                    return true;
                });
            }

            if (! $repo->add(self::KEY_PREFIX.'redeemed:'.$token, true, $this->defaultTtlSeconds)) {
                return false;
            }
            $record = $this->get($token);
            if ($record === null) {
                return false;
            }
            $record['consumed'] = true;
            $repo->put(self::KEY_PREFIX.'ticket:'.$token, $record, $this->defaultTtlSeconds);

            return true;
        }

        $record = $this->tickets->get($token);
        if ($record === null || ($record['consumed'] ?? false) === true) {
            return false;
        }
        $record['consumed'] = true;
        $this->tickets->put($token, $record);

        return true;
    }

    public function markConsumed(string $token): void
    {
        $this->consumeOnce($token);
    }

    public function revoke(string $token): void
    {
        $repo = $this->resolveCache();
        if ($repo instanceof Repository) {
            $repo->forget(self::KEY_PREFIX.'ticket:'.$token);
            $repo->forget(self::KEY_PREFIX.'redeemed:'.$token);

            return;
        }
        $this->tickets->forget($token);
    }

    public function purgeAll(): void
    {
        $this->tickets->clear();
    }

    public function memoryCount(): int
    {
        return $this->tickets->count();
    }

    public function reset(): void
    {
        $this->tickets->clear();
    }

    private function resolveCache(): ?CacheRepository
    {
        if ($this->cache instanceof Repository) {
            return $this->cache;
        }
        if (! function_exists('app') || ! app()->bound('cache')) {
            return null;
        }

        $configured = app()->bound('config') ? app('config')->get('content.preview_cache_store') : null;
        if (is_string($configured) && $configured !== '') {
            return app('cache')->store($configured);
        }

        $default = app()->bound('config') ? (string) app('config')->get('cache.default', 'file') : 'file';
        // Avoid unmigrated database cache table or non-persistent array driver when persisting across requests.
        $storeName = in_array($default, ['database', 'array', 'null', ''], true) ? 'file' : $default;

        return app('cache')->store($storeName);
    }
}
