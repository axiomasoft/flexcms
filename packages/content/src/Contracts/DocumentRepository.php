<?php

declare(strict_types=1);

namespace Flex\Content\Contracts;

use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\ReferenceSet;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\RevisionKey;
use Flex\Foundation\Context\ExecutionContext;

/**
 * Public read contract over Content-owned document/revision storage, preventing
 * cross-package imports of `Flex\Content\Internal\DocumentRows`.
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
