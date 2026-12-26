<?php

declare(strict_types=1);

namespace FlexCMS\Content;

use CoreX\Context\Contracts\WorkScopeRunner;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\MenuBody;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Internal\ContentAuthorizer;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Sites\Context\SiteDataContext;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;

/** Explicit creation of the site's navigation draft; Publication pins its sealed revision. */
final readonly class CreateMenu
{
    public function __construct(
        private DocumentRows $rows,
        private SaveDraft $saveDraft,
        private BlockRegistry $registry,
        private ContentAuthorizer $authorizer,
    ) {}

    public function handle(SiteScope $scope, Viewer $viewer, string $locale): string
    {
        $this->authorizer->assertAllowed($scope, $viewer, 'write');

        return DB::transaction(fn (): string => app(WorkScopeRunner::class)->run(app(SiteDataContext::class)->current(), function () use ($scope, $viewer, $locale): string {
            $this->authorizer->assertAllowed($scope, $viewer, 'write', 'main-menu');
            $key = new DocumentKey($scope, 'main-menu', $locale);
            $this->rows->lockCreation($scope, 'main-menu');
            $node = $this->rows->findNode($scope, 'main-menu');
            if ($node !== null && $node['kind'] !== NodeKind::Menu) {
                throw new ContentException('node_kind_conflict', 409, 'Navigation ID belongs to another document kind.');
            }
            if ($node === null) {
                $this->rows->createNode($scope, 'main-menu', NodeKind::Menu);
            }
            if (! $this->rows->readDraft($scope, $key) instanceof DraftDocument) {
                if ($this->rows->latestRevisionNumber($scope, $key) > 0) {
                    throw new ContentException('revision_exists', 409, 'Resume the menu revision explicitly.');
                }
                $this->saveDraft->handle($scope, $viewer,
                    new DraftPatch('main-menu', $locale, 0, $this->registry->releaseId, 'create-menu-'.$locale, []),
                    new DraftDocument(1, 1, NodeKind::Menu, $key, 0, null, new MenuBody([])));
            }

            return 'main-menu';
        }));
    }
}
