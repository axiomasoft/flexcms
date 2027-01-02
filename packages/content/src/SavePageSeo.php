<?php

declare(strict_types=1);

namespace Flex\Content;

use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\PageBody;
use Flex\Content\Editing\PageSeoPatch;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Internal\ContentAuthorizer;
use Flex\Content\Internal\DocumentRows;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;

/**
 * Changes only the SEO fields of a page draft. Without a draft it continues the latest revision.
 * Blocks stay as they are, so it works without a block release, unlike SaveDraft.
 */
final readonly class SavePageSeo
{
    public function __construct(
        private DocumentRows $rows,
        private ContentAuthorizer $authorizer,
    ) {}

    public function handle(ExecutionContext $scope, Principal $viewer, PageSeoPatch $patch): DraftDocument
    {
        if ($patch->operationKey === '') {
            throw new ContentException('invalid_operation_key', 422, 'operation_key must be non-empty.');
        }
        $this->authorizer->assertAllowed($scope, $viewer, 'write', $patch->nodeId);

        return $this->rows->db()->transaction(function () use ($scope, $viewer, $patch): DraftDocument {
            $node = $this->rows->lockNode($scope, $patch->nodeId, $patch->documentId);
            if (($node['kind'] ?? null) !== NodeKind::Page) {
                throw new ContentException('hidden', 404, 'Page is unavailable.');
            }
            $key = new DocumentKey($scope, $node['node_id'], $patch->locale);
            $row = $this->rows->lockDraftRow($scope, $key);
            $author = $this->authorizer->assertAllowed($scope, $viewer, 'write', $patch->nodeId)->principalId();
            $current = $row['document'] ?? null;
            $inputHash = $patch->inputHash();

            if ($row !== null && $row['operation_key'] === $patch->operationKey) {
                if ($current === null || $row['author_id'] !== $author || ! hash_equals($row['input_hash'], $inputHash)) {
                    throw new ContentException('idempotency_conflict', 409, 'Operation key already used with different payload or author.');
                }

                return $current;
            }
            if ($patch->expectedVersion !== ($row['version'] ?? 0)) {
                throw new ContentException('version_conflict', 409, 'Draft version does not match the command.');
            }
            if ($row !== null && $row['discarded']) {
                throw new ContentException('version_conflict', 409, 'The draft was discarded.');
            }
            $base = $current ?? $this->rows->latestRevision($scope, $key)?->toDraftDocument()
                ?? throw new ContentException('version_conflict', 409, 'SEO requires a page draft or a sealed revision.');
            if (! $base->body instanceof PageBody) {
                throw new ContentException('hidden', 404, 'Page is unavailable.');
            }
            $body = new PageBody($base->body->parentId, $base->body->slug, array_replace($base->body->seo, $patch->fields), $base->body->slots);

            return $this->rows->save(
                $key, $base->withBody($body, $patch->expectedVersion + 1), $patch->operationKey, $inputHash, $author, $row['version'] ?? null,
            );
        });
    }
}
