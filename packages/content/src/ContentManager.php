<?php

declare(strict_types=1);

namespace FlexCMS\Content;

use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\Revision;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\Editing\DraftReceipt;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/**
 * Clean, typed facade for page/menu creation, draft editing, revision sealing,
 * and workspace listings.
 */
final readonly class ContentManager
{
    public function __construct(
        private DocumentRepository $documents,
        private CreatePage $createPage,
        private CreateMenu $createMenu,
        private SaveDraft $saveDraft,
        private SealRevision $sealRevision,
        private PageWorkspace $workspace,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function createPage(SiteScope $scope, Viewer $viewer, array $input): string
    {
        return $this->createPage->handle($scope, $viewer, static fn (): array => $input);
    }

    public function createMenu(SiteScope $scope, Viewer $viewer, string $locale): string
    {
        return $this->createMenu->handle($scope, $viewer, $locale);
    }

    public function readDraft(SiteScope $scope, string $nodeId, string $locale): ?DraftDocument
    {
        return $this->documents->readDraft($scope, new DocumentKey($scope, $nodeId, $locale));
    }

    public function readRevision(SiteScope $scope, string $nodeId, string $locale, int $revision): Revision
    {
        return $this->documents->read($scope, new RevisionKey(new DocumentKey($scope, $nodeId, $locale), $revision));
    }

    public function saveDraft(
        SiteScope $scope,
        Viewer $viewer,
        DraftPatch $patch,
        ?DraftDocument $initial = null,
    ): DraftReceipt {
        return $this->saveDraft->handle($scope, $viewer, $patch, $initial);
    }

    public function sealRevision(SiteScope $scope, Viewer $viewer, SealRequest $request): RevisionKey
    {
        return $this->sealRevision->handle($scope, $viewer, $request);
    }

    /**
     * @param  array<string, array<string, int>>  $published
     * @return list<array<string, mixed>>
     */
    public function listPages(SiteScope $scope, Viewer $viewer, array $published = []): array
    {
        return $this->workspace->index($scope, $viewer, published: $published);
    }
}
