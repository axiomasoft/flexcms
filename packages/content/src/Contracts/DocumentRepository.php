<?php

declare(strict_types=1);

namespace Flex\Content\Contracts;

use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DraftDocument;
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

    /**
     * Reads the documents of a release. The result has the shape and the order of the input.
     * A missing revision fails like `read()`.
     *
     * @param  array<string, array<string, int>>  $revisions  Revision numbers by node and locale, as in a manifest.
     * @return array<string, array<string, Revision>>
     */
    public function readMany(ExecutionContext $scope, array $revisions): array;

    /**
     * Indexed references of the same revisions. A revision without references has an empty set.
     *
     * @param  array<string, array<string, int>>  $revisions
     * @return array<string, array<string, ReferenceSet>>
     */
    public function readReferences(ExecutionContext $scope, array $revisions): array;
}
