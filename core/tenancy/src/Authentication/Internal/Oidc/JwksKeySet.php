<?php

declare(strict_types=1);

namespace Flex\Tenancy\Authentication\Internal\Oidc;

use Closure;
use Firebase\JWT\JWK;
use Flex\Tenancy\Authentication\Exceptions\OidcAuthenticationException;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Http\Client\Factory as HttpFactory;
use Packman\Attributes\Internal;
use Throwable;

/**
 * JWKS fetch/cache WITHOUT `Firebase\JWT\CachedKeySet` (no PSR-6 in
 * this tree, and a raw PSR-18 client would not be `Http::fake()`-able).
 * `$http->get($jwksUri)` → `JWK::parseKeySet()` → `$cache->store()->put()`.
 * Parsing always happens before writing to cache so an empty or malformed
 * JWKS response can never poison the cache.
 * On an unknown `kid` (AS rotated its signing key), exactly ONE forced
 * refetch runs, gated by a separate cooldown cache key — otherwise an
 * attacker-controlled `kid` becomes a JWKS-endpoint DoS lever.
 *
 * @internal
 */
#[Internal]
final readonly class JwksKeySet
{
    private const string CACHE_KEY_PREFIX = 'tnt_oidc_jwks:';

    private const string COOLDOWN_KEY_PREFIX = 'tnt_oidc_jwks_refetch_cooldown:';

    /**
     * @param  (Closure(array<string, mixed>): array<string, mixed>)|null  $keySetParser
     */
    public function __construct(
        private HttpFactory $http,
        private CacheFactory $cache,
        private ?string $cacheStore,
        private int $cacheTtl,
        private int $refetchCooldownSeconds,
        private ?Closure $keySetParser = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function keysForVerification(string $jwksUri, string $kid): array
    {
        $store = $this->cache->store($this->cacheStore);
        $cacheKey = self::CACHE_KEY_PREFIX.md5($jwksUri);
        $cached = $store->get($cacheKey);

        if (is_array($cached)) {
            /** @var array<string, mixed> $cached */
            try {
                $keys = $this->parseKeySet($cached);
            } catch (OidcAuthenticationException) {
                $store->forget($cacheKey);
                $keys = null;
            }

            if ($keys !== null) {
                if (array_key_exists($kid, $keys)) {
                    return $keys;
                }

                return $this->forceRefetch($jwksUri, $keys);
            }
        }

        $jwks = $this->fetch($jwksUri);
        $keys = $this->parseKeySet($jwks);
        $store->put($cacheKey, $jwks, $this->cacheTtl);

        return $keys;
    }

    /**
     * @param  array<string, mixed>  $fallbackKeys
     * @return array<string, mixed>
     */
    private function forceRefetch(string $jwksUri, array $fallbackKeys): array
    {
        $store = $this->cache->store($this->cacheStore);
        $cooldownKey = self::COOLDOWN_KEY_PREFIX.md5($jwksUri);

        // Cooldown active: someone already forced a refetch for this JWKS
        // very recently and the kid is STILL unknown — the cached (already
        // fresh) copy is the answer, not another AS round-trip.
        if ($store->has($cooldownKey)) {
            return $fallbackKeys;
        }

        $store->put($cooldownKey, true, $this->refetchCooldownSeconds);

        $jwks = $this->fetch($jwksUri);
        $keys = $this->parseKeySet($jwks);
        $store->put(self::CACHE_KEY_PREFIX.md5($jwksUri), $jwks, $this->cacheTtl);

        return $keys;
    }

    /**
     * @param  array<string, mixed>  $jwks
     * @return array<string, mixed>
     */
    private function parseKeySet(array $jwks): array
    {
        try {
            $keys = $this->keySetParser !== null
                ? ($this->keySetParser)($jwks)
                : JWK::parseKeySet($jwks);
        } catch (Throwable) {
            throw OidcAuthenticationException::jwksFetchFailed();
        }

        if ($keys === []) {
            throw OidcAuthenticationException::jwksFetchFailed();
        }

        return $keys;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetch(string $jwksUri): array
    {
        $response = $this->http->createPendingRequest()->get($jwksUri);

        if ($response->failed()) {
            throw OidcAuthenticationException::jwksFetchFailed();
        }

        $json = $response->json();

        if (! is_array($json)) {
            throw OidcAuthenticationException::jwksFetchFailed();
        }

        /** @var array<string, mixed> $json */
        return $json;
    }
}
