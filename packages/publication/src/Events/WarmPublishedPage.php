<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Events;

use CoreX\Messaging\Data\MessageEnvelope;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Contracts\PageCache;
use FlexCMS\Publication\Data\GenerationRef;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\WarmResult;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\InMemoryPageCache;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/**
 * Handles publication.changed v1 (envelope v2) for cache warming (C4 / T11):
 * - Verifies bound worker context (SiteScope, Viewer, ResolveSite, ModuleRegistry) (T11-R1-04).
 * - Verifies contract, envelope version, site identity, and FULL physical DataScope binding + restoreEpoch FIRST.
 * - Reads the confirmed manifest & route map by generation reference (event carries ZERO page URLs).
 * - Ignores stale generations, stale epochs, mismatched physical scopes, and mismatched manifest hashes.
 * - NEVER modifies pub_heads; writes ONLY to cache keys scoped to that exact generation, release/theme digest, & epoch.
 */
final readonly class WarmPublishedPage
{
    public function __construct(
        private GenerationRepository $generations,
        private PageCache $cache,
        private PublicationAuthorizer $authorizer = new PublicationAuthorizer,
    ) {}

    public function handle(SiteScope $scope, Viewer $viewer, MessageEnvelope $envelope): WarmResult
    {
        $this->authorizer->assertWorkerContext($scope, $viewer);

        if ($envelope->contract() !== 'publication.changed.v1' || $envelope->envelopeVersion !== 2) {
            throw new PublicationException('invalid_event_contract', 422, 'Expected publication.changed.v1 envelope v2.');
        }

        $payload = $envelope->payload->toArray();
        $eventInstall = is_string($payload['installationId'] ?? null) ? $payload['installationId'] : '';
        $eventSite = is_string($payload['siteId'] ?? null) ? $payload['siteId'] : '';
        $eventEpoch = is_string($payload['restoreEpoch'] ?? null) ? $payload['restoreEpoch'] : '';
        $eventGenStr = is_string($payload['generation'] ?? null) ? $payload['generation'] : '';
        $eventHash = is_string($payload['manifestHash'] ?? null) ? $payload['manifestHash'] : '';

        if (preg_match('/^g([1-9][0-9]*)$/', $eventGenStr, $m) !== 1) {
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

        // 2b. Full trusted physical DataScope binding check (T11-R1-04).
        if (
            $envelope->scope->accountId !== $scope->accountId
            || $envelope->scope->workspaceId !== $scope->workspaceId
            || $envelope->scope->deploymentId !== $scope->physical->deploymentId
            || $envelope->scope->bindingId !== $scope->physical->bindingId
            || $envelope->scope->bindingGeneration !== $scope->physical->bindingGeneration
            || $envelope->scope->accountIncarnation !== $scope->physical->accountIncarnation
        ) {
            return new WarmResult('skipped_physical_scope_mismatch', $eventGen, 0, []);
        }

        // 3. Compare against active head (NEVER moves head!).
        $head = $this->generations->head($scope);
        if ($head->generation === null || $eventGen < $head->generation) {
            return new WarmResult('skipped_stale_generation', $eventGen, 0, []);
        }
        if ($eventGen > $head->generation) {
            return new WarmResult('skipped_uncommitted_generation', $eventGen, 0, []);
        }

        // 4. Load confirmed manifest & verify manifestHash.
        $manifest = $this->generations->load($scope, new GenerationRef($scope->installationId, $scope->siteId, $eventGen));
        if (! $manifest instanceof Manifest || ! hash_equals($manifest->manifestHash, $eventHash)) {
            return new WarmResult('skipped_hash_mismatch', $eventGen, 0, []);
        }

        // 5. Read confirmed route map by generation reference and warm cache ONLY under this generation's keys.
        $routes = $this->generations->listRoutesForGeneration($scope, $eventGen);
        $warmedKeys = [];
        $releaseDigest = is_string($manifest->assets['releaseDigest'] ?? null)
            ? $manifest->assets['releaseDigest']
            : hash('sha256', $manifest->release);
        $themeDigest = is_string($manifest->assets['themeDigest'] ?? null)
            ? $manifest->assets['themeDigest']
            : hash('sha256', $manifest->theme);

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
