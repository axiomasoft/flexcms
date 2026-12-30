<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Search;

use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Publication\Contracts\ReleaseRepository;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Search\Data\ScopedSearchDocument;
use Throwable;

/**
 * Projects published pages from the active release into site- and locale-scoped
 * {@see ScopedSearchDocument} records suitable for PostgreSQL FTS or external drivers.
 * Only canonical, indexable pages in the active release are projected (never drafts).
 */
final readonly class PublishedPageSearchProjector
{
    public function __construct(
        private ReleaseRepository $releases,
        private DocumentRepository $documents,
    ) {}

    /**
     * @return list<ScopedSearchDocument>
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

        $routes = $this->releases->listRoutesForRelease($ctx, $manifest->releaseNo);
        $docs = [];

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

            try {
                $rev = $this->documents->read($ctx, new RevisionKey(new DocumentKey($ctx, $nodeId, $locale), $revNo));
            } catch (Throwable) {
                continue;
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
            $path = CompileRoutes::encodeCanonicalPath(is_string($route['normalized_path'] ?? null) ? $route['normalized_path'] : '/');

            $docs[] = new ScopedSearchDocument(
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
