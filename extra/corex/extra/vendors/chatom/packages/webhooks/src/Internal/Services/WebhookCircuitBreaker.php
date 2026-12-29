<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Packman\Attributes\Internal;

/** Short-lived per-tenant, per-endpoint circuit breaker backed by cache to shield workers during downstream outages. */
#[Internal]
final readonly class WebhookCircuitBreaker
{
    public const int FAILURE_THRESHOLD = 5;

    public const int FAILURE_WINDOW_SECONDS = 120;

    public const int COOLDOWN_SECONDS = 30;

    public function __construct(
        private CacheFactory $cache,
        private TenantContext $tenants,
    ) {}

    public function isOpen(SpaceId $space, string $endpointId): bool
    {
        $until = $this->cache->store()->get($this->openKey($space, $endpointId));

        return is_int($until) && $until > time();
    }

    public function recordSuccess(SpaceId $space, string $endpointId): void
    {
        $store = $this->cache->store();
        $store->forget($this->openKey($space, $endpointId));
        $store->forget($this->failureKey($space, $endpointId));
    }

    public function recordFailure(SpaceId $space, string $endpointId): bool
    {
        $store = $this->cache->store();
        $key = $this->failureKey($space, $endpointId);
        // Initialize fixed window once with add() and increment atomically so concurrent workers do not lose counts.
        $store->add($key, 0, self::FAILURE_WINDOW_SECONDS);
        $incremented = $store->increment($key);

        if (is_int($incremented)) {
            $failures = $incremented;
        } else {
            $current = $store->get($key);
            $failures = (is_int($current) ? $current : 0) + 1;
            $store->put($key, $failures, self::FAILURE_WINDOW_SECONDS);
        }

        if ($failures >= self::FAILURE_THRESHOLD) {
            $store->put(
                $this->openKey($space, $endpointId),
                time() + self::COOLDOWN_SECONDS,
                self::COOLDOWN_SECONDS,
            );

            return true;
        }

        return false;
    }

    private function failureKey(SpaceId $space, string $endpointId): string
    {
        return 'chatom:webhook:cb:fail:'.$this->scopeHash($space, $endpointId);
    }

    private function openKey(SpaceId $space, string $endpointId): string
    {
        return 'chatom:webhook:cb:open:'.$this->scopeHash($space, $endpointId);
    }

    private function scopeHash(SpaceId $space, string $endpointId): string
    {
        $tenant = $this->tenants->current()?->value;
        $tenantScope = $tenant === null ? 'central' : 'tenant:'.$tenant;

        return hash('sha256', $tenantScope."\0".$space->value."\0".$endpointId);
    }
}
