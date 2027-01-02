<?php

declare(strict_types=1);

namespace Flex\Content;

use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\Revision;
use Flex\Content\Internal\ContentAuthorizer;
use Flex\Content\Internal\DocumentRows;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;

final readonly class PageWorkspace
{
    public function __construct(private DocumentRows $rows, private ContentAuthorizer $authorizer) {}

    /** @return list<array{nodeId: string, title: string}> */
    public function navigationTargets(ExecutionContext $scope, Principal $viewer, string $locale): array
    {
        if (! $this->canList($scope, $viewer)) {
            return [];
        }

        $targets = [];
        foreach ($this->rows->navigationPages($scope, $locale) as $handle => $body) {
            $targets[] = ['nodeId' => $handle, 'title' => self::title($body)];
        }

        return $targets;
    }

    private function canList(ExecutionContext $scope, Principal $viewer): bool
    {
        // These grants apply to the site, so a check per page would repeat the same answer.
        // SaveDraft checks the chosen target again inside the write.
        $this->authorizer->assertAllowed($scope, $viewer, 'panel');

        return $this->authorizer->can($scope, $viewer, 'preview') && $this->authorizer->can($scope, $viewer, 'read');
    }

    private static function title(PageBody $body): string
    {
        $title = $body->seo['title'] ?? null;

        return is_string($title) && trim($title) !== '' ? $title : $body->slug;
    }

    /**
     * @param  array<string, array<string, int>>  $published  Revisions from the Publication owner.
     * @param  array<string, array<string, string>>  $publishedPaths  Canonical paths from the same generation.
     * @return list<array<string, mixed>>
     */
    public function index(ExecutionContext $scope, Principal $viewer, string $title = '', string $status = '', array $published = [], array $publishedPaths = []): array
    {
        if (! $this->canList($scope, $viewer)) {
            return [];
        }
        /** @var array<string, array<string, DraftDocument|Revision>> $documents */
        $documents = [];
        $entries = [];
        $latest = $this->rows->latestPageRevisions($scope);
        $drafts = $this->rows->readPageDrafts($scope);
        $shown = $wanted = [];
        foreach ($latest as $nodeId => $locales) {
            foreach ($locales as $locale => $number) {
                $revision = $shown[$nodeId][$locale] = $published[$nodeId][$locale] ?? ($number === 0 ? null : $number);
                if ($revision !== null && ! isset($drafts[$nodeId][$locale])) {
                    $wanted[$nodeId][$locale] = $revision;
                }
            }
        }
        $sealed = $this->rows->readMany($scope, $wanted);
        foreach ($shown as $nodeId => $locales) {
            foreach ($locales as $locale => $revision) {
                $draft = $drafts[$nodeId][$locale] ?? null;
                $document = $draft ?? $sealed[$nodeId][$locale] ?? null;
                if ($document === null || ! $document->body instanceof PageBody) {
                    continue;
                }
                $key = new DocumentKey($scope, "{$nodeId}", $locale);
                $documents[$locale][$key->nodeId] = $document;
                $entries[] = [$key, $draft, $document, $revision, $published[$nodeId][$locale] ?? null];
            }
        }
        $pages = [];
        foreach ($entries as [$key, $draft, $document, $revision, $activeRevision]) {
            $body = $document->body;
            if (! $body instanceof PageBody) {
                continue;
            }
            $name = self::title($body);
            $state = $draft instanceof DraftDocument ? 'draft' : 'revision';
            if (($title !== '' && mb_stripos($name, $title) === false) || ($status !== '' && $status !== $state)) {
                continue;
            }
            $pages[] = ['nodeId' => $key->nodeId, 'title' => $name, 'locale' => $key->locale,
                'path' => ! $draft instanceof DraftDocument && $activeRevision !== null
                    ? ($publishedPaths[$key->nodeId][$key->locale] ?? null)
                    : $this->draftPath($scope->locale, $key->locale, $key->nodeId, $documents[$key->locale]),
                'activePath' => $activeRevision === null ? null : ($publishedPaths[$key->nodeId][$key->locale] ?? null),
                'draftVersion' => $draft?->version,
                'revision' => $revision, 'activeRevision' => $activeRevision, 'status' => $state,
                'editorUrl' => '/admin/pages/'.rawurlencode($key->nodeId).'/edit?locale='.rawurlencode($key->locale)];
        }

        return $pages;
    }

    /**
     * A calculation for visible draft documents; published addresses belong to Publication.
     *
     * @param  array<string, DraftDocument|Revision>  $documents
     */
    private function draftPath(string $primaryLocale, string $locale, string $nodeId, array $documents): ?string
    {
        $segments = [];
        $seen = [];
        $cursor = $nodeId;
        while ($cursor !== null) {
            if (isset($seen[$cursor]) || ! isset($documents[$cursor])) {
                return null;
            }
            $seen[$cursor] = true;
            $body = $documents[$cursor]->body;
            if (! $body instanceof PageBody) {
                return null;
            }
            if ($body->slug === 'home' && $body->parentId === null) {
                break;
            }
            // Do not revalidate saved W1 input while reading the workspace.
            $segments[] = $body->slug;
            $cursor = $body->parentId;
        }
        $segments = array_reverse($segments);
        if ($locale !== $primaryLocale) {
            array_unshift($segments, $locale);
        }

        return $segments === [] ? '/' : '/'.implode('/', $segments);
    }
}
