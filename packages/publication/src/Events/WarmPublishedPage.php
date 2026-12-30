<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Events;

use FlexCMS\Foundation\Messaging\Data\MessageEnvelope;
use FlexCMS\Publication\Contracts\PageCache;
use FlexCMS\Publication\Contracts\ReleaseRepository;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\ReleaseRef;
use FlexCMS\Publication\Data\WarmResult;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\InMemoryPageCache;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\Internal\ScopeContext;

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

    public function handle(object $scope, ?object $viewer, MessageEnvelope $envelope): WarmResult
    {
        $ctx = ScopeContext::from($scope);
        $this->authorizer->assertWorkerContext($ctx, $viewer);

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

        // 1. Site & installation check.
        if ($eventInstall !== $ctx->installationId || $eventSite !== $ctx->siteId) {
            return new WarmResult('skipped_site_mismatch', $eventReleaseNo, 0, []);
        }

        // 2. Restore epoch check (old epoch jobs are stopped immediately without warming!).
        if ($eventEpoch !== $ctx->restoreEpoch || $envelope->scope->restoreEpoch !== $ctx->restoreEpoch) {
            return new WarmResult('skipped_stale_epoch', $eventReleaseNo, 0, []);
        }

        // 2b. Full trusted physical DataScope binding check when physical binding info is present.
        if (
            $ctx->deploymentId !== 'default'
            && (
                $envelope->scope->accountId !== $ctx->tenantId
                || $envelope->scope->workspaceId !== $ctx->workspaceId
                || $envelope->scope->deploymentId !== $ctx->deploymentId
                || $envelope->scope->bindingId !== $ctx->bindingId
                || $envelope->scope->bindingGeneration !== $ctx->bindingGeneration
                || $envelope->scope->accountIncarnation !== $ctx->accountIncarnation
            )
        ) {
            return new WarmResult('skipped_physical_scope_mismatch', $eventReleaseNo, 0, []);
        }

        // 3. Compare against active head (NEVER moves head!).
        $head = $this->releases->head($ctx);
        if ($head->releaseNo === null || $eventReleaseNo < $head->releaseNo) {
            return new WarmResult('skipped_stale_release', $eventReleaseNo, 0, []);
        }
        if ($eventReleaseNo > $head->releaseNo) {
            return new WarmResult('skipped_uncommitted_release', $eventReleaseNo, 0, []);
        }

        // 4. Load confirmed manifest & verify manifestHash.
        $manifest = $this->releases->load($ctx, new ReleaseRef($ctx->installationId, $ctx->siteId, $eventReleaseNo));
        if (! $manifest instanceof Manifest || ! hash_equals($manifest->manifestHash, $eventHash)) {
            return new WarmResult('skipped_hash_mismatch', $eventReleaseNo, 0, []);
        }

        // 5. Read confirmed route map by release reference and warm cache ONLY under this release's keys.
        $routes = $this->releases->listRoutesForRelease($ctx, $eventReleaseNo);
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
                scope: $ctx,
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
