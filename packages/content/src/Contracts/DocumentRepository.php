<?php

declare(strict_types=1);

namespace FlexCMS\Content\Contracts;

use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\ReferenceSet;
use FlexCMS\Content\Documents\Revision;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Foundation\Context\ExecutionContext;

/**
 * Public read contract over Content-owned document/revision storage, preventing
 * cross-package imports of `FlexCMS\Content\Internal\DocumentRows`.
 */
interface DocumentRepository
{
    /** @return list<DocumentKey> */
    public function pageKeys(ExecutionContext $scope): array;

    /** @return list<string> */
    public function sectionIds(ExecutionContext $scope): array;

    public function read(ExecutionContext $scope, RevisionKey $key): Revision;

    public function readDraft(ExecutionContext $scope, DocumentKey $key): ?DraftDocument;

    public function latestRevisionNumber(ExecutionContext $scope, DocumentKey $key): int;

    public function readReferences(ExecutionContext $scope, RevisionKey $key, NodeKind $kind = NodeKind::Page): ReferenceSet;
}
