<?php

declare(strict_types=1);

namespace Flex\Publication\Search;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\Revision;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\PublishedSearchDocument;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Routes\CompileRoutes;

/**
 * Projects published pages from the active release into site- and locale-scoped
 * {@see PublishedSearchDocument} records suitable for PostgreSQL FTS or external drivers.
 * Only canonical, indexable pages in the active release are projected (never drafts).
 */
final readonly class PublishedPageSearchProjector
{
    public function __construct(
        private ReleaseRepository $releases,
        private DocumentRepository $documents,
    ) {}

    /**
     * @return list<PublishedSearchDocument>
     */
    public function projectActiveRelease(ExecutionContext $ctx, ?string $localeFilter = null): array
    {
        $head = $this->releases->head($ctx);
        if ($head->releaseNo === null) {
            return [];
        }

        $manifest = $this->releases->load($ctx, $head);
        if (! $manifest instanceof Manifest) {
            return [];
        }

        return $this->projectManifest($ctx, $manifest, $localeFilter);
    }

    /**
     * @return list<PublishedSearchDocument>
     */
    public function projectManifest(ExecutionContext $ctx, Manifest $manifest, ?string $localeFilter = null): array
    {
        $routes = $this->releases->listRoutesForRelease($ctx, $manifest->releaseNo);
        $eligible = [];
        $requested = [];

        foreach ($routes as $route) {
            if (($route['kind'] ?? '') !== 'canonical' || ! (bool) ($route['indexable'] ?? false)) {
                continue;
            }
            $locale = is_string($route['locale'] ?? null) ? $route['locale'] : $ctx->locale;
            if ($localeFilter !== null && $localeFilter !== '' && $locale !== $localeFilter) {
                continue;
            }
            $nodeId = is_string($route['target'] ?? null) ? $route['target'] : '';
            if ($nodeId === '') {
                continue;
            }
            $revNo = $manifest->documents[$nodeId][$locale] ?? null;
            if (! is_int($revNo) || $revNo < 1) {
                continue;
            }

            $eligible[] = [
                'nodeId' => $nodeId,
                'locale' => $locale,
                'revNo' => $revNo,
                'normalizedPath' => is_string($route['normalized_path'] ?? null) ? $route['normalized_path'] : '/',
            ];
            $requested[$nodeId][$locale] = $revNo;
        }

        if ($requested === []) {
            return [];
        }

        $loaded = $this->documents->readMany($ctx, $requested);
        $docs = [];

        foreach ($eligible as $entry) {
            $nodeId = $entry['nodeId'];
            $locale = $entry['locale'];
            $revNo = $entry['revNo'];
            $rev = $loaded[$nodeId][$locale] ?? null;
            if (! $rev instanceof Revision) {
                throw new PublicationException(
                    'missing_revision',
                    404,
                    "Missing revision for {$nodeId} ({$locale}) r{$revNo}.",
                    ['nodeId' => $nodeId, 'locale' => $locale, 'revision' => $revNo],
                );
            }

            if (! $rev->body instanceof PageBody) {
                continue;
            }

            $seo = $rev->body->seo;
            $title = is_string($seo['title'] ?? null) && trim($seo['title']) !== '' ? trim($seo['title']) : $rev->body->slug;
            $description = is_string($seo['description'] ?? null) ? trim($seo['description']) : '';
            $bodyArray = $rev->body->toArray();
            $slots = is_array($bodyArray['slots'] ?? null) ? $bodyArray['slots'] : [];
            $bodyText = $this->extractPlainText($slots);
            $path = CompileRoutes::encodeCanonicalPath($entry['normalizedPath']);

            $docs[] = new PublishedSearchDocument(
                id: $nodeId.':'.$locale,
                scopeId: $ctx->scope->scopeId,
                locale: $locale,
                visibility: 'public',
                payload: [
                    'nodeId' => $nodeId,
                    'releaseNo' => $manifest->releaseNo,
                    'revision' => $revNo,
                    'slug' => $rev->body->slug,
                    'path' => $path,
                    'title' => $title,
                    'description' => $description,
                    'body' => $bodyText,
                ],
            );
        }

        return $docs;
    }

    /**
     * @param  array<array-key, mixed>  $slots
     */
    private function extractPlainText(array $slots): string
    {
        $chunks = [];
        $walk = static function (mixed $value) use (&$walk, &$chunks): void {
            if (is_string($value)) {
                $clean = trim(strip_tags($value));
                if ($clean !== '' && ! str_starts_with($clean, 'http://') && ! str_starts_with($clean, 'https://')) {
                    $chunks[] = $clean;
                }

                return;
            }
            if (! is_array($value)) {
                return;
            }
            foreach ($value as $k => $v) {
                if (in_array($k, ['instance', 'type', 'schemaVersion', 'slot', 'variant', 'fileRef', 'href', 'url', 'ctaHref', 'sectionId'], true)) {
                    continue;
                }
                $walk($v);
            }
        };

        foreach ($slots as $placements) {
            if (! is_array($placements)) {
                continue;
            }
            foreach ($placements as $placement) {
                if (is_array($placement) && isset($placement['overrides'])) {
                    $walk($placement['overrides']);
                }
            }
        }

        return implode(' ', $chunks);
    }
}
