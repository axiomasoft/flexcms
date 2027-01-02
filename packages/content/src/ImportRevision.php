<?php

declare(strict_types=1);

namespace Flex\Content;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\ReferenceSet;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Documents\ValidatedDocument;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Internal\ContentAuthorizer;
use Flex\Content\Internal\DocumentRows;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;

/**
 * Appends a sealed revision that was created on another site.
 *
 * The stored row is the same as after SealRevision, so every reader can verify it. Blocks are
 * validated against the local block release only when the revision is prepared for publication.
 */
final readonly class ImportRevision
{
    public function __construct(
        private DocumentRows $rows,
        private ContentAuthorizer $authorizer,
        private CollectReferences $collectReferences,
    ) {}

    /** @param array<string, mixed> $envelope Document with its `nodeId`, `locale`, `format` and `schemaVersion`. */
    public function handle(
        ExecutionContext $scope,
        Principal $actor,
        int $revision,
        array $envelope,
        string $source,
        ?string $expectedDocumentId = null,
    ): ReferenceSet {
        $this->authorizer->assertAllowed($scope, $actor, 'seal');

        return $this->rows->db()->transaction(function () use ($scope, $actor, $revision, $envelope, $source, $expectedDocumentId): ReferenceSet {
            $nodeId = is_string($envelope['nodeId'] ?? null) ? $envelope['nodeId'] : '';
            $node = $this->rows->lockNode($scope, $nodeId, $expectedDocumentId) ?? throw new ContentException('hidden', 404, "Node '{$nodeId}' not found.");
            $author = $this->authorizer->assertAllowed($scope, $actor, 'seal', $nodeId);
            $document = DraftDocument::fromEnvelopeArray($scope, $node['kind'], $this->rows->stored($envelope), 0);
            $key = new RevisionKey(new DocumentKey($scope, $nodeId, $document->key->locale), $revision);
            if ($this->rows->latestRevisionNumber($scope, $key->document) + 1 !== $revision) {
                throw new ContentException('version_conflict', 409, "Revision {$revision} of '{$nodeId}' is out of sequence.");
            }
            $hash = $document->canonicalHash($key->label($node['kind']));
            $references = $this->collectReferences->handle($scope, new ValidatedDocument($document, $hash), $key);
            $this->rows->append($scope, new Revision(
                key: $key,
                format: $document->format,
                schemaVersion: $document->schemaVersion,
                kind: $node['kind'],
                body: $document->body,
                authorId: $author->principalId(),
                source: $source,
                documentHash: $hash,
                createdAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
            ), $references);

            $persisted = $this->rows->readReferences($scope, [$nodeId => [$document->key->locale => $revision]]);

            return $persisted[$nodeId][$document->key->locale] ?? new ReferenceSet([]);
        });
    }
}
