<?php

declare(strict_types=1);

namespace FlexCMS\Content;

use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Internal\ContentAuthorizer;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

final readonly class PageWorkspace
{
    public function __construct(private DocumentRows $rows, private ContentAuthorizer $authorizer) {}

    /**
     * @param  array<string, array<string, int>>  $published  Revisions from the Publication owner.
     * @param  array<string, array<string, string>>  $publishedPaths  Canonical paths from the same generation.
     */
    public function index(SiteScope $scope, Viewer $viewer, string $title = '', string $status = '', array $published = [], array $publishedPaths = []): array
    {
        $this->authorizer->assertAllowed($scope, $viewer, 'panel');
        if (! $this->authorizer->can($scope, $viewer, 'preview') || ! $this->authorizer->can($scope, $viewer, 'read')) {
            return [];
        }
        $documents = [];
        $entries = [];
        foreach ($this->rows->pageKeys($scope) as $key) {
            if (! $this->authorizer->can($scope, $viewer, 'preview', $key->nodeId)
                || ! $this->authorizer->can($scope, $viewer, 'read', $key->nodeId)) {
                continue;
            }
            $draft = $this->rows->readDraft($scope, $key);
            $activeRevision = $published[$key->nodeId][$key->locale] ?? null;
            $latestRevision = $this->rows->latestRevisionNumber($scope, $key);
            $revision = $activeRevision ?? ($latestRevision ?: null);
            $document = $draft ?? ($revision === null ? null : $this->rows->read($scope, new RevisionKey($key, $revision)));
            if ($document === null) {
                continue;
            }
            $documents[$key->locale][$key->nodeId] = $document;
            $entries[] = [$key, $draft, $document, $revision, $activeRevision];
        }
        $pages = [];
        foreach ($entries as [$key, $draft, $document, $revision, $activeRevision]) {
            $name = $document->body->seo['title'] ?? '';
            if (! is_string($name) || trim($name) === '') {
                $name = $document->body->slug;
            }
            $state = $draft !== null ? 'draft' : 'revision';
            if (($title !== '' && mb_stripos($name, $title) === false) || ($status !== '' && $status !== $state)) {
                continue;
            }
            $pages[] = ['nodeId' => $key->nodeId, 'title' => $name, 'locale' => $key->locale,
                'path' => $draft === null && $activeRevision !== null
                    ? ($publishedPaths[$key->nodeId][$key->locale] ?? null)
                    : $this->draftPath($scope->locale, $key->locale, $key->nodeId, $documents[$key->locale]),
                'activePath' => $activeRevision === null ? null : ($publishedPaths[$key->nodeId][$key->locale] ?? null),
                'draftVersion' => $draft?->version,
                'revision' => $revision, 'activeRevision' => $activeRevision, 'status' => $state,
                'editorUrl' => '/admin/content/editor/'.$key->nodeId.'?locale='.rawurlencode($key->locale)];
        }

        return $pages;
    }

    /** A calculation for visible draft documents; published addresses belong to Publication. */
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
