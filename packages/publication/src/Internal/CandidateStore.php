<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Internal;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Publication\Contracts\CatalogRouteAdapter;
use FlexCMS\Publication\Data\PublicationCandidate;
use FlexCMS\Sites\SiteScope;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;

/**
 * Ephemeral server-side TTL store for prepared PublicationCandidates bound to
 * (installationId, siteId, ownerId, sessionId, candidateId) via Laravel Cache (T11-R1-06).
 * Survives across independent HTTP requests / Laravel boots without adding DDL tables.
 * Safe to lose: replay of already-committed commands reads permanent pub_generations receipt first.
 */
final class CandidateStore
{
    /** @var array<string, CatalogRouteAdapter> Ephemeral in-process adapters keyed by composite slot key */
    private array $adapters = [];

    /** @var array<string, list<string>> Tracked keys for session/all clearing */
    private array $trackedBySession = [];

    /** @var array<string, true> */
    private array $trackedIndexKeys = [];

    public function __construct(
        private readonly ?CacheRepository $cache = null,
        private readonly ?string $storeName = null,
    ) {}

    public function put(PublicationCandidate $candidate): void
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $ttl = max(1, $candidate->expiresAt->getTimestamp() - $now->getTimestamp());

        $slotKey = $this->slotKey(
            $candidate->scope->installationId,
            $candidate->scope->siteId,
            $candidate->ownerId,
            $candidate->sessionId,
            $candidate->candidateId,
        );

        $store = $this->store();
        $store->put($slotKey, $candidate->toCacheArray(), $ttl);

        if ($candidate->changeSet->catalogAdapter instanceof CatalogRouteAdapter) {
            $this->adapters[$slotKey] = $candidate->changeSet->catalogAdapter;
        } else {
            unset($this->adapters[$slotKey]);
        }

        // Maintain a small collision-free metadata index per candidateId so cross-site/owner/session
        // probes receive exact status codes without ever overwriting another session's payload.
        $idxKey = $this->indexKey($candidate->candidateId);
        $index = $store->get($idxKey);
        $entries = is_array($index) ? $index : [];
        $entries[$slotKey] = [
            'installationId' => $candidate->scope->installationId,
            'siteId' => $candidate->scope->siteId,
            'ownerId' => $candidate->ownerId,
            'sessionId' => $candidate->sessionId,
            'expiresAt' => $candidate->expiresAt->format(DATE_ATOM),
        ];
        $store->put($idxKey, $entries, max($ttl, 60));

        $this->trackedBySession[$candidate->sessionId][] = $slotKey;
        $this->trackedIndexKeys[$idxKey] = true;
    }

    /**
     * Exact scoped lookup by (SiteScope, ownerId, sessionId, candidateId).
     */
    public function getScoped(
        SiteScope $scope,
        string $ownerId,
        string $sessionId,
        string $candidateId,
    ): ?PublicationCandidate {
        $slotKey = $this->slotKey(
            $scope->installationId,
            $scope->siteId,
            $ownerId,
            $sessionId,
            $candidateId,
        );

        $raw = $this->store()->get($slotKey);
        if (! is_array($raw)) {
            return null;
        }

        $adapter = $this->adapters[$slotKey]
            ?? (app()->bound(CatalogRouteAdapter::class) ? app(CatalogRouteAdapter::class) : null);

        return PublicationCandidate::fromCacheArray($raw, $adapter);
    }

    /**
     * Returns metadata entries recorded under candidateId (never payload) to classify
     * cross-site, wrong-owner, wrong-session, or expired lookups accurately.
     *
     * @return list<array{installationId: string, siteId: string, ownerId: string, sessionId: string, expiresAt: string}>
     */
    public function inspectMetadata(string $candidateId): array
    {
        $raw = $this->store()->get($this->indexKey($candidateId));

        return is_array($raw) ? array_values($raw) : [];
    }

    public function forgetScoped(
        SiteScope $scope,
        string $ownerId,
        string $sessionId,
        string $candidateId,
    ): void {
        $slotKey = $this->slotKey(
            $scope->installationId,
            $scope->siteId,
            $ownerId,
            $sessionId,
            $candidateId,
        );
        $store = $this->store();
        $store->forget($slotKey);
        unset($this->adapters[$slotKey]);

        $idxKey = $this->indexKey($candidateId);
        $index = $store->get($idxKey);
        if (is_array($index)) {
            unset($index[$slotKey]);
            if ($index === []) {
                $store->forget($idxKey);
            } else {
                $store->put($idxKey, $index, 60);
            }
        }
    }

    public function forget(string $candidateId): void
    {
        $store = $this->store();
        $idxKey = $this->indexKey($candidateId);
        $index = $store->get($idxKey);
        if (is_array($index)) {
            foreach (array_keys($index) as $slotKey) {
                $store->forget((string) $slotKey);
                unset($this->adapters[(string) $slotKey]);
            }
        }
        $store->forget($idxKey);
    }

    public function clearSession(string $sessionId): void
    {
        $store = $this->store();
        foreach ($this->trackedBySession[$sessionId] ?? [] as $slotKey) {
            $store->forget($slotKey);
            unset($this->adapters[$slotKey]);
        }
        unset($this->trackedBySession[$sessionId]);

        foreach (array_keys($this->trackedIndexKeys) as $idxKey) {
            $index = $store->get($idxKey);
            if (! is_array($index)) {
                continue;
            }
            foreach ($index as $slotKey => $meta) {
                if (($meta['sessionId'] ?? null) === $sessionId) {
                    $store->forget((string) $slotKey);
                    unset($this->adapters[(string) $slotKey], $index[$slotKey]);
                }
            }
            if ($index === []) {
                $store->forget($idxKey);
            } else {
                $store->put($idxKey, $index, 60);
            }
        }
    }

    public function clearAll(): void
    {
        $store = $this->store();
        foreach ($this->trackedBySession as $keys) {
            foreach ($keys as $slotKey) {
                $store->forget($slotKey);
            }
        }
        foreach (array_keys($this->trackedIndexKeys) as $idxKey) {
            $index = $store->get($idxKey);
            if (is_array($index)) {
                foreach (array_keys($index) as $slotKey) {
                    $store->forget((string) $slotKey);
                }
            }
            $store->forget($idxKey);
        }
        $this->adapters = [];
        $this->trackedBySession = [];
        $this->trackedIndexKeys = [];
    }

    private function store(): CacheRepository
    {
        if ($this->cache instanceof Repository) {
            return $this->cache;
        }
        $configured = $this->storeName ?? config('publication.candidate_cache_store');

        return is_string($configured) && $configured !== ''
            ? Cache::store($configured)
            : Cache::store();
    }

    private function slotKey(
        string $installationId,
        string $siteId,
        string $ownerId,
        string $sessionId,
        string $candidateId,
    ): string {
        return 'pub:cand:'.hash('sha256', implode('|', [
            $installationId,
            $siteId,
            $ownerId,
            $sessionId,
            $candidateId,
        ]));
    }

    private function indexKey(string $candidateId): string
    {
        return 'pub:cand:idx:'.hash('sha256', $candidateId);
    }
}
