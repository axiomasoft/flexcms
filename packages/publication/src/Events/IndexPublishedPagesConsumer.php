<?php

declare(strict_types=1);

namespace Flex\Publication\Events;

use Flex\Foundation\Context\ExecutionContext;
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
final readonly class IndexPublishedPagesConsumer
{
    public const string CONSUMER_NAME = 'flexcms/publication:index_published_pages';

    public function __construct(
        private ReleaseRepository $releases,
        private PublishedPageSearchProjector $projector,
        private PageCache $cache,
    ) {}

    public function handle(ExecutionContext $context, PublicationReleased $event): void
    {
        if ($event->restoreEpoch !== $context->restoreEpoch) {
            return;
        }

        $head = $this->releases->head($context);
        if ($head->releaseNo !== $event->releaseNo) {
            return;
        }

        $manifest = $this->releases->load($context, new ReleaseRef($context->installationId, $context->scope->scopeId, $event->releaseNo));
        if (! $manifest instanceof Manifest || ! hash_equals($manifest->manifestHash, $event->manifestHash)) {
            return;
        }

        /** @var array<string, list<array{id: string, scopeId: string, locale: string, visibility: string, payload: array<string, mixed>}>> $byLocale */
        $byLocale = [];
        $routes = $this->releases->listRoutesForRelease($context, $event->releaseNo);
        foreach ($routes as $route) {
            if (($route['kind'] ?? '') === 'canonical') {
                $locale = is_string($route['locale'] ?? null) && $route['locale'] !== ''
                    ? $route['locale']
                    : $context->locale;
                $byLocale[$locale] ??= [];
            }
        }
        $byLocale[$context->locale] ??= [];

        foreach ($this->projector->projectManifest($context, $manifest) as $doc) {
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
                PublishedPageSearchService::indexCacheKey($context, $event->releaseNo, $locale),
                [
                    'releaseNo' => $event->releaseNo,
                    'manifestHash' => $manifest->manifestHash,
                    'documents' => $documents,
                ],
            );
        }
    }
}
