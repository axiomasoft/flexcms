<?php

declare(strict_types=1);

namespace Flex\Publication\Events;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Messaging\Contracts\OutboxEventConsumer;
use Flex\Outbox\Classic\ClassicOutboxEvent;
use Flex\Publication\Contracts\PageCache;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\ReleaseRef;
use Flex\Publication\Search\PublishedPageSearchProjector;
use Flex\Publication\Search\PublishedPageSearchService;

/**
 * Outbox consumer that projects published indexable pages into PageCache
 * for every locale of the newly activated release.
 */
final readonly class IndexPublishedPagesConsumer implements OutboxEventConsumer
{
    public const string CONSUMER_NAME = 'flexcms/publication:index_published_pages';

    public function __construct(
        private ReleaseRepository $releases,
        private PublishedPageSearchProjector $projector,
        private PageCache $cache,
    ) {}

    public function consume(ExecutionContext $context, ClassicOutboxEvent $event): void
    {
        $payload = $event->payload;
        $eventInstall = is_string($payload['installationId'] ?? null) ? $payload['installationId'] : '';
        $eventSite = is_string($payload['siteId'] ?? null) ? $payload['siteId'] : '';
        $eventEpoch = is_string($payload['restoreEpoch'] ?? null) ? $payload['restoreEpoch'] : '';
        $eventReleaseNo = $payload['releaseNo'] ?? null;
        $eventHash = is_string($payload['manifestHash'] ?? null) ? $payload['manifestHash'] : '';

        if (! is_int($eventReleaseNo) || $eventReleaseNo < 1) {
            return;
        }
        if ($eventInstall !== $context->installationId || $eventSite !== $context->scope->scopeId) {
            return;
        }
        if ($eventEpoch !== $context->restoreEpoch) {
            return;
        }

        $head = $this->releases->head($context);
        if ($head->releaseNo !== $eventReleaseNo) {
            return;
        }

        $manifest = $this->releases->load($context, new ReleaseRef($context->installationId, $context->scope->scopeId, $eventReleaseNo));
        if (! $manifest instanceof Manifest || ! hash_equals($manifest->manifestHash, $eventHash)) {
            return;
        }

        /** @var array<string, list<array{id: string, scopeId: string, locale: string, visibility: string, payload: array<string, mixed>}>> $byLocale */
        $byLocale = [];
        $routes = $this->releases->listRoutesForRelease($context, $eventReleaseNo);
        foreach ($routes as $route) {
            if (($route['kind'] ?? '') === 'canonical') {
                $locale = is_string($route['locale'] ?? null) && $route['locale'] !== ''
                    ? $route['locale']
                    : $context->locale;
                $byLocale[$locale] ??= [];
            }
        }
        $byLocale[$context->locale] ??= [];

        foreach ($this->projector->projectActiveRelease($context) as $doc) {
            $byLocale[$doc->locale][] = [
                'id' => $doc->id,
                'scopeId' => $doc->scopeId,
                'locale' => $doc->locale,
                'visibility' => $doc->visibility,
                'payload' => $doc->payload,
            ];
        }

        foreach ($byLocale as $locale => $documents) {
            $this->cache->put(
                PublishedPageSearchService::indexCacheKey($context, $eventReleaseNo, $locale),
                [
                    'releaseNo' => $eventReleaseNo,
                    'manifestHash' => $manifest->manifestHash,
                    'documents' => $documents,
                ],
            );
        }
    }
}
