<?php

declare(strict_types=1);

namespace Flex\Content;

use Closure;
use Flex\Content\Data\PageCreation;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Editing\DraftPatch;
use Flex\Content\Editing\PageMetadataInput;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Internal\ContentAuthorizer;
use Flex\Content\Internal\DocumentRows;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Render\Data\BlockRegistry;
use Illuminate\Database\ConnectionInterface;

/** Creates Content's node and first draft under one admission and transaction. */
final readonly class CreatePage
{
    public function __construct(
        private DocumentRows $rows,
        private SaveDraft $saveDraft,
        private BlockRegistry $registry,
        private ContentAuthorizer $authorizer,
        private PageMetadataInput $metadata,
        private ConnectionInterface $connection,
    ) {}

    /**
     * Payload is read only after scope, principal and write authorization.
     *
     * @param  Closure(): array<string, mixed>  $input
     */
    public function handle(ExecutionContext $scope, Principal $viewer, Closure $input): string
    {
        $this->authorizer->assertAllowed($scope, $viewer, 'write');

        return $this->connection->transaction(function () use ($scope, $viewer, $input): string {
            $principal = $this->authorizer->assertAllowed($scope, $viewer, 'write');
            $page = PageCreation::fromArray($scope, $input(), $this->metadata);
            $nodeId = $page->key->nodeId;
            $this->rows->lockCreation($scope, $nodeId);
            $creation = $this->rows->creation($scope, $nodeId);
            if ($creation !== null) {
                if ($creation['author'] !== $principal->principalId() || ! hash_equals($creation['inputHash'], $page->inputHash)) {
                    throw new ContentException('idempotency_conflict', 409, 'Repeat key was used for another input or author.');
                }

                return $nodeId;
            }
            if ($this->rows->findNode($scope, $nodeId) !== null) {
                throw new ContentException('idempotency_conflict', 409, 'Creation identity has no matching receipt.');
            }
            $this->rows->createNode($scope, $nodeId, NodeKind::Page);
            $initial = new DraftDocument(1, 1, NodeKind::Page, $page->key, 0, null, $page->body);
            $this->saveDraft->handle(
                $scope,
                $viewer,
                new DraftPatch($nodeId, $page->key->locale, 0, $this->registry->releaseId, $page->operationKey, []),
                $initial,
            );
            $this->rows->rememberCreation($scope, $page->key, $principal->principalId(), $page->inputHash);

            return $nodeId;
        });
    }
}
