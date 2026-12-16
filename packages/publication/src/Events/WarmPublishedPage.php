<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Events;

use CoreX\Messaging\Data\MessageEnvelope;
use FlexCMS\Publication\Contracts\PageCache;
use FlexCMS\Publication\Data\GenerationRef;
use FlexCMS\Publication\Data\WarmResult;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Publication\Internal\InMemoryPageCache;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/**
 * Handles publication.changed v1 (envelope v2) for cache warming (C4 / T11):
 * - Verifies contract, envelope version, site identity, and restoreEpoch FIRST.
 * - Reads the confirmed manifest & route map by generation reference (event carries ZERO page URLs).
 * - Ignores stale generations, stale epochs, and mismatched manifest hashes.
 * - NEVER modifies pub_heads; writes ONLY to cache keys scoped to that exact generation & epoch.
 */
final readonly class WarmPublishedPage
{
    public function __construct(
        private GenerationRows $generations,
        private PageCache $cache,
    ) {}

    public function handle(SiteScope $scope, Viewer $viewer, MessageEnvelope $envelope): WarmResult
    {
        if ($envelope->contract() !== 'publication.changed.v1' || $envelope->envelopeVersion !== 2) {
            throw new PublicationException('invalid_event_contract', 422, 'Expected publication.changed.v1 envelope v2.');
        }

        $payload = $envelope->payload->toArray();
        $eventInstall = (string) ($payload['installationId'] ?? '');
        $eventSite = (string) ($payload['siteId'] ?? '');
        $eventEpoch = (string) ($payload['restoreEpoch'] ?? '');
        $eventGenStr = (string) ($payload['generation'] ?? '');
        $eventHash = (string) ($payload['manifestHash'] ?? '');

        if (!preg_match('/^g([1-9][0-9]*)$/', $eventGenStr, $m)) {
            throw new PublicationException('invalid_event_generation', 422, "Invalid generation label '{$eventGenStr}'.");
        }
        $eventGen = (int) $m[1];

        // 1. Site & installation check.
        if ($eventInstall !== $scope->installationId || $eventSite !== $scope->siteId) {
            return new WarmResult('skipped_site_mismatch', $eventGen, 0, []);
        }

        // 2. Restore epoch check (old epoch jobs are stopped immediately without warming!).
        if ($eventEpoch !== $scope->physical->restoreEpoch || $envelope->scope->restoreEpoch !== $scope->physical->restoreEpoch) {
            return new WarmResult('skipped_stale_epoch', $eventGen, 0, []);
        }

        // 3. Compare against active head (NEVER moves head!).
        $head = $this->generations->head($scope);
        if ($head->generation === null || $eventGen < $head->generation) {
            return new WarmResult('skipped_stale_generation', $eventGen, 0, []);
        }
        if ($eventGen > $head->generation) {
            // Uncommitted or unknown generation relative to current head -> skip safely.
            return new WarmResult('skipped_uncommitted_generation', $eventGen, 0, []);
        }

        // 4. Load confirmed manifest & verify manifestHash.
        $manifest = $this->generations->load($scope, new GenerationRef($scope->installationId, $scope->siteId, $eventGen));
        if ($manifest === null || !hash_equals($manifest->manifestHash, $eventHash)) {
            return new WarmResult('skipped_hash_mismatch', $eventGen, 0, []);
        }

        // 5. Read confirmed route map by generation reference and warm cache ONLY under this generation's keys.
        $routes = $this->generations->listRoutesForGeneration($scope, $eventGen);
        $warmedKeys = [];
        $releaseDigest = hash('sha256', $manifest->release);
        $themeDigest = hash('sha256', $manifest->theme);

        foreach ($routes as $route) {
            if ($route['kind'] !== 'canonical' || $route['owner'] !== 'cms.content') {
                continue;
            }
            $nodeId = $route['target'];
            $locale = $route['locale'];
            $cacheKey = InMemoryPageCache::buildKey(
                scope: $scope,
                locale: $locale,
                generation: $eventGen,
                releaseDigest: $releaseDigest,
                themeDigest: $themeDigest,
                nodeId: $nodeId,
                representation: 'html',
                contractVersion: 1,
            );
            $this->cache->put($cacheKey, [
                'generation' => $eventGen,
                'manifestHash' => $manifest->manifestHash,
                'nodeId' => $nodeId,
                'locale' => $locale,
                'revision' => $manifest->nodes[$nodeId][$locale] ?? null,
                'normalizedPath' => $route['normalized_path'],
                'theme' => $manifest->theme,
                'release' => $manifest->release,
            ]);
            $warmedKeys[] = $cacheKey;
        }

        return new WarmResult(
            status: 'warmed',
            generation: $eventGen,
            warmedPages: count($warmedKeys),
            cacheKeys: $warmedKeys,
        );
    }
}
