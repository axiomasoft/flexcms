<?php

declare(strict_types=1);

namespace Flex\Publication\Events;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Messaging\Data\MessageEnvelope;
use Flex\Publication\Contracts\PageCache;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\ReleaseRef;
use Flex\Publication\Data\WarmResult;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Internal\InMemoryPageCache;
use Flex\Publication\Internal\PublicationAuthorizer;

/**
 * Handles publication.released v1 (envelope v2) for cache warming:
 * - Verifies contract, envelope version, site identity, and FULL physical DataScope binding + restoreEpoch FIRST.
 * - Reads the confirmed manifest & route map by release_no reference.
 * - Ignores stale releases, stale epochs, mismatched physical scopes, and mismatched manifest hashes.
 * - NEVER modifies pub_release_heads; writes ONLY to cache keys scoped to that exact release_no & epoch.
 */
final readonly class WarmPublishedPage
{
    public function __construct(
        private ReleaseRepository $releases,
        private PageCache $cache,
        private PublicationAuthorizer $authorizer = new PublicationAuthorizer,
    ) {}

    public function handle(
        ExecutionContext $scope,
        ?Principal $viewer,
        MessageEnvelope $envelope,
        ?DataScope $expectedDataScope = null,
    ): WarmResult {
        $this->authorizer->assertWorkerContext($scope, $viewer);

        if ($envelope->contract() !== 'publication.released.v1' || $envelope->envelopeVersion !== 2) {
            throw new PublicationException('invalid_event_contract', 422, 'Expected publication.released.v1 envelope v2.');
        }

        $payload = $envelope->payload->toArray();
        $eventInstall = is_string($payload['installationId'] ?? null) ? $payload['installationId'] : '';
        $eventSite = is_string($payload['siteId'] ?? null) ? $payload['siteId'] : '';
        $eventEpoch = is_string($payload['restoreEpoch'] ?? null) ? $payload['restoreEpoch'] : '';
        $rawRel = $payload['releaseNo'] ?? null;
        $eventHash = is_string($payload['manifestHash'] ?? null) ? $payload['manifestHash'] : '';

        if (! is_int($rawRel) || $rawRel < 1) {
            throw new PublicationException('invalid_event_release', 422, 'Event payload requires positive integer releaseNo.');
        }
        $eventReleaseNo = $rawRel;

        $siteId = $scope->scope->scopeId;

        // 1. Site & installation check.
        if ($eventInstall !== $scope->installationId || $eventSite !== $siteId) {
            return new WarmResult('skipped_site_mismatch', $eventReleaseNo, 0, []);
        }

        // 2. Restore epoch check (old epoch jobs are stopped immediately without warming!).
        if ($eventEpoch !== $scope->restoreEpoch || $envelope->scope->restoreEpoch !== $scope->restoreEpoch) {
            return new WarmResult('skipped_stale_epoch', $eventReleaseNo, 0, []);
        }

        // 2b. Logical & optional full trusted physical DataScope binding check.
        if (
            $envelope->scope->accountId !== $scope->tenantId
            || ($envelope->scope->workspaceId !== null && $envelope->scope->workspaceId !== $siteId)
            || ($expectedDataScope instanceof DataScope && (
                $envelope->scope->deploymentId !== $expectedDataScope->deploymentId
                || $envelope->scope->bindingId !== $expectedDataScope->bindingId
                || $envelope->scope->bindingGeneration !== $expectedDataScope->bindingGeneration
                || $envelope->scope->accountIncarnation !== $expectedDataScope->accountIncarnation
                || $envelope->scope->workspaceId !== $expectedDataScope->workspaceId
            ))
        ) {
            return new WarmResult('skipped_physical_scope_mismatch', $eventReleaseNo, 0, []);
        }

        // 3. Compare against active head (NEVER moves head!).
        $head = $this->releases->head($scope);
        if ($head->releaseNo === null || $eventReleaseNo < $head->releaseNo) {
            return new WarmResult('skipped_stale_release', $eventReleaseNo, 0, []);
        }
        if ($eventReleaseNo > $head->releaseNo) {
            return new WarmResult('skipped_uncommitted_release', $eventReleaseNo, 0, []);
        }

        // 4. Load confirmed manifest & verify manifestHash.
        $manifest = $this->releases->load($scope, new ReleaseRef($scope->installationId, $siteId, $eventReleaseNo));
        if (! $manifest instanceof Manifest || ! hash_equals($manifest->manifestHash, $eventHash)) {
            return new WarmResult('skipped_hash_mismatch', $eventReleaseNo, 0, []);
        }

        // 5. Read confirmed route map by release reference and warm cache ONLY under this release's keys.
        $routes = $this->releases->listRoutesForRelease($scope, $eventReleaseNo);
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
            $docId = (string) $route['target'];
            $locale = (string) $route['locale'];
            $cacheKey = InMemoryPageCache::buildKey(
                scope: $scope,
                locale: $locale,
                releaseNo: $eventReleaseNo,
                releaseDigest: $releaseDigest,
                themeDigest: $themeDigest,
                documentId: $docId,
                representation: 'html',
                contractVersion: 1,
            );
            $this->cache->put($cacheKey, [
                'releaseNo' => $eventReleaseNo,
                'manifestHash' => $manifest->manifestHash,
                'documentId' => $docId,
                'locale' => $locale,
                'revision' => $manifest->documents[$docId][$locale] ?? null,
                'normalizedPath' => $route['normalized_path'],
                'theme' => $manifest->theme,
                'release' => $manifest->release,
            ]);
            $warmedKeys[] = $cacheKey;
        }

        return new WarmResult(
            status: 'warmed',
            generation: $eventReleaseNo,
            warmedPages: count($warmedKeys),
            cacheKeys: $warmedKeys,
        );
    }
}
