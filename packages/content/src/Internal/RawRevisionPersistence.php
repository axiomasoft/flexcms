<?php

declare(strict_types=1);

namespace Flex\Content\Internal;

use Closure;
use Flex\Access\Contracts\AccessChecker;
use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\ReferenceReader;
use Flex\Content\Documents\ReferenceSet;
use Flex\Content\Editing\RevisionRequest;
use Flex\Content\Exceptions\ContentException;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * Raw-JSON revision sealer and `cms_references` multiset reader/CTE query.
 * Invoked exclusively through `Flex\Content\SealRevision`.
 */
final readonly class RawRevisionPersistence
{
    public function __construct(
        private ConnectionInterface $connection,
        private AccessChecker $accessChecker,
        private CollectReferences $collectReferences = new CollectReferences,
    ) {}

    /**
     * @param  ?Closure(ReferenceSet): ReferenceSet  $referenceMutator  Optional fault-injection hook for testing multiset guard rollback
     * @return array{documentId: string, locale: string, revision: int, documentHash: string, referenceCount: int}
     */
    public function seal(
        ExecutionContext $ctx,
        RevisionRequest $request,
        Principal $principal,
        ?Closure $referenceMutator = null,
    ): array {
        $this->assertAuthorized($principal);

        $siteId = $ctx->scope->scopeId;
        $documentId = strtolower($request->documentId);
        $authorId = $principal->principalId();

        /** @var array{documentId: string, locale: string, revision: int, documentHash: string, referenceCount: int} $result */
        $result = $this->connection->transaction(function () use ($ctx, $principal, $siteId, $documentId, $request, $authorId, $referenceMutator): array {
            $this->assertAuthorized($principal);

            $variant = $this->connection->table('cms_document_variants')
                ->where('installation_id', $ctx->installationId)
                ->where('site_id', $siteId)
                ->where('document_id', $documentId)
                ->where('locale', $request->locale)
                ->lockForUpdate()
                ->first();

            if (! $variant instanceof stdClass) {
                throw new ContentException('document_not_found', 404, "Variant '{$documentId}/{$request->locale}' not found.");
            }

            $draft = $this->connection->table('cms_drafts')
                ->where('installation_id', $ctx->installationId)
                ->where('site_id', $siteId)
                ->where('document_id', $documentId)
                ->where('locale', $request->locale)
                ->lockForUpdate()
                ->first();

            if (! $draft instanceof stdClass) {
                throw new ContentException('draft_not_found', 404, "Draft not found for '{$documentId}/{$request->locale}'.");
            }

            $currentVersion = is_int($draft->version ?? null) || is_numeric($draft->version ?? null) ? (int) $draft->version : 0;
            if ($currentVersion !== $request->expectedDraftVersion) {
                throw new ContentException(
                    'version_conflict',
                    409,
                    "Expected draft version {$request->expectedDraftVersion}, found {$currentVersion}.",
                );
            }

            /** @var mixed $decoded */
            $decoded = json_decode(is_string($draft->document ?? null) ? $draft->document : '{}', true, flags: JSON_THROW_ON_ERROR);
            /** @var array<string, mixed> $docArray */
            $docArray = is_array($decoded) ? $decoded : [];
            $docArray['documentId'] = $documentId;
            $docArray['locale'] = $request->locale;
            $docArray['format'] = $request->format;
            $docArray['schemaVersion'] = $request->schemaVersion;

            $maxRow = $this->connection->selectOne(
                'SELECT COALESCE(MAX(revision), 0) AS max_rev
                   FROM cms_revisions
                  WHERE installation_id = ? AND site_id = ? AND document_id = ? AND locale = ?',
                [$ctx->installationId, $siteId, $documentId, $request->locale],
            );
            $nextRevision = ($maxRow instanceof stdClass && is_numeric($maxRow->max_rev ?? null) ? (int) $maxRow->max_rev : 0) + 1;

            $docJson = json_encode($docArray, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $docHash = hash('sha256', $docJson);
            $source = $request->source === 'draft' ? "draft:v{$currentVersion}" : $request->source;

            $this->connection->statement(
                'INSERT INTO cms_revisions
                    (installation_id, site_id, document_id, locale, revision, format, schema_version, document, author_id, source, document_hash, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb), ?, ?, ?, clock_timestamp())',
                [
                    $ctx->installationId,
                    $siteId,
                    $documentId,
                    $request->locale,
                    $nextRevision,
                    $request->format,
                    $request->schemaVersion,
                    $docJson,
                    $authorId !== '' ? $authorId : '00000000-0000-7000-8000-000000000000',
                    $source,
                    $docHash,
                ],
            );

            $sourceKey = "{$documentId}/r{$nextRevision}";
            $expectedRefs = $this->collectReferences->collectDocumentArray($docArray, $sourceKey);
            $toPersist = $referenceMutator instanceof Closure ? $referenceMutator($expectedRefs) : $expectedRefs;

            foreach ($toPersist->entries as $entry) {
                $this->connection->statement(
                    'INSERT INTO cms_references
                        (installation_id, site_id, document_id, locale, revision, ordinal, kind, target, location, field_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb), ?)',
                    [
                        $ctx->installationId,
                        $siteId,
                        $documentId,
                        $request->locale,
                        $nextRevision,
                        $entry->ordinal,
                        $entry->kind,
                        $entry->target,
                        $entry->locationJson(),
                        $entry->fieldId,
                    ],
                );
            }

            $persisted = $this->readReferences($ctx, $documentId, $request->locale, $nextRevision, $sourceKey);
            if (! $expectedRefs->equalsMultiset($persisted)) {
                throw new ContentException(
                    'reference_multiset_mismatch',
                    500,
                    'Persisted cms_references multiset does not match document traversal.',
                );
            }

            return [
                'documentId' => $documentId,
                'locale' => $request->locale,
                'revision' => $nextRevision,
                'documentHash' => $docHash,
                'referenceCount' => $persisted->count(),
            ];
        });

        return $result;
    }

    public function readReferences(
        ExecutionContext $ctx,
        string $documentId,
        string $locale,
        int $revision,
        ?string $sourceKey = null,
    ): ReferenceSet {
        return (new ReferenceReader($this->connection))->readReferences($ctx, $documentId, $locale, $revision, $sourceKey);
    }

    /**
     * Exact K07 / DDL-04 CTE query for incoming references scoped strictly to the target release manifest.
     *
     * @param  list<array{document_id: string, locale: string, revision: int}>  $revisionMap
     * @return list<array{document_id: string, locale: string, revision: int, ordinal: int, location: array<string, mixed>, field_id: string}>
     */
    public function incomingReferences(
        ExecutionContext $ctx,
        string $kind,
        string $target,
        array $revisionMap,
    ): array {
        return (new ReferenceReader($this->connection))->incomingReferences($ctx, $kind, $target, $revisionMap);
    }

    private function assertAuthorized(Principal $principal): void
    {
        if (! $this->accessChecker->allowed($principal, 'cms.document', 'write')) {
            throw new ContentException('forbidden', 403, 'Principal lacks cms.document write permission.');
        }
    }
}
