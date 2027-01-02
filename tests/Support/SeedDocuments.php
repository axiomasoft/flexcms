<?php

declare(strict_types=1);

namespace Tests\Support;

use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Documents\ValidatedDocument;
use Flex\Content\Internal\DocumentRows;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Seeds documents through the repository that the application reads, without rights or block validation.
 * Tests of those rules call SaveDraft and SealRevision.
 */
final readonly class SeedDocuments
{
    public const string AUTHOR = '01950000-0000-7000-8000-000000000099';

    private DocumentRows $rows;

    public function __construct(ConnectionInterface $connection, private string $author = self::AUTHOR)
    {
        $this->rows = new DocumentRows($connection);
    }

    /** @param array<string, mixed> $fields Fields of the body. They replace the fields of an existing draft. */
    public function draft(ExecutionContext $ctx, string $nodeId, array $fields, string $operationKey = 'seed'): DraftDocument
    {
        $key = new DocumentKey($ctx, $nodeId, $ctx->locale);
        $row = $this->rows->lockDraftRow($ctx, $key);
        $kind = $this->rows->findNode($ctx, $nodeId)['kind'] ?? throw new \LogicException("Document {$nodeId} was not created.");
        $existing = isset($row['document']) ? $row['document']->toEnvelopeArray() : [
            'format' => 1, 'schemaVersion' => 1, 'nodeId' => $nodeId, 'locale' => $ctx->locale,
        ] + ($kind === NodeKind::Page ? ['seo' => [], 'slots' => []] : []);
        $version = ($row['version'] ?? 0) + 1;

        return $this->rows->save(
            $key,
            DraftDocument::fromEnvelopeArray($ctx, $kind, $fields + $existing, $version),
            $operationKey.'-'.$version,
            hash('sha256', $operationKey),
            $this->author,
            $row['version'] ?? null,
        );
    }

    /** @return array{documentId: string, locale: string, revision: int, documentHash: string, referenceCount: int} */
    public function seal(ExecutionContext $ctx, string $nodeId): array
    {
        $key = new DocumentKey($ctx, $nodeId, $ctx->locale);
        $document = $this->rows->readDraft($ctx, $key) ?? throw new \LogicException('The draft was not saved.');
        $revision = new RevisionKey($key, $this->rows->latestRevisionNumber($ctx, $key) + 1);
        $hash = $document->canonicalHash($revision->label($document->kind));
        $references = (new CollectReferences)->handle($ctx, new ValidatedDocument($document, $hash), $revision);
        $this->rows->append($ctx, new Revision(
            key: $revision,
            format: $document->format,
            schemaVersion: $document->schemaVersion,
            kind: $document->kind,
            body: $document->body,
            authorId: $this->author,
            source: 'draft:v'.$document->version,
            documentHash: $hash,
            createdAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        ), $references);

        return [
            'documentId' => $nodeId, 'locale' => $ctx->locale, 'revision' => $revision->revision,
            'documentHash' => $hash, 'referenceCount' => $references->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array{documentId: string, locale: string, revision: int, documentHash: string, referenceCount: int}
     */
    public function sealed(ExecutionContext $ctx, string $nodeId, array $fields, string $operationKey = 'seed'): array
    {
        $this->draft($ctx, $nodeId, $fields, $operationKey);

        return $this->seal($ctx, $nodeId);
    }
}
