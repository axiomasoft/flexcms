<?php

declare(strict_types=1);

namespace FlexCMS\Content;

use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Internal\{ContentAuthorizer, DocumentRows};
use FlexCMS\Sites\{SiteScope, Viewer};

final readonly class PageWorkspace
{
    public function __construct(private DocumentRows $rows, private ContentAuthorizer $authorizer) {}

    /** @param array<string, array<string, int>> $published Revisions from the Publication owner. */
    public function index(SiteScope $scope, Viewer $viewer, string $title = '', string $status = '', array $published = []): array
    {
        $this->authorizer->assertAllowed($scope, $viewer, 'panel');
        if (!$this->authorizer->can($scope, $viewer, 'preview') || !$this->authorizer->can($scope, $viewer, 'read')) {
            return [];
        }
        $pages = [];
        foreach ($this->rows->pageKeys($scope) as $key) {
            if (!$this->authorizer->can($scope, $viewer, 'preview', $key->nodeId)
                || !$this->authorizer->can($scope, $viewer, 'read', $key->nodeId)) {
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
            $name = $document->body->seo['title'] ?? $document->body->slug;
            $state = $draft !== null ? 'draft' : 'revision';
            if (($title !== '' && mb_stripos($name, $title) === false) || ($status !== '' && $status !== $state)) {
                continue;
            }
            $pages[] = ['nodeId' => $key->nodeId, 'title' => $name, 'locale' => $key->locale,
                'path' => '/'.$document->body->slug, 'draftVersion' => $draft?->version,
                'revision' => $revision, 'activeRevision' => $activeRevision, 'status' => $state,
                'editorUrl' => '/admin/content/editor/'.$key->nodeId.'?locale='.rawurlencode($key->locale)];
        }

        return $pages;
    }
}
