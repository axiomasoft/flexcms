<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use Closure;
use FlexCMS\Access\Contracts\AccessChecker;
use FlexCMS\Content\Documents\CollectReferences;
use FlexCMS\Content\Documents\ReferenceEntry;
use FlexCMS\Content\Documents\ReferenceSet;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * Clean-slate v2 revision sealer: atomically seals a draft into `cms_revisions` +
 * `cms_references` with monotonic revision numbering and exact multiset verification.
 */
final readonly class SealRevision
{
    public function __construct(
        private ConnectionInterface $connection,
        private CollectReferences $collectReferences = new CollectReferences,
        private ?AccessChecker $accessChecker = null,
    ) {}

    /**
     * @param  ?Closure(ReferenceSet): ReferenceSet  $referenceMutator  Optional fault-injection hook for testing multiset guard rollback
     * @return array{documentId: string, locale: string, revision: int, documentHash: string, referenceCount: int}
     */
    public function handle(
        ExecutionContext $ctx,
        RevisionRequest $request,
        ?Closure $referenceMutator = null,
        ?Principal $principal = null,
    ): array {
        $this->assertAuthorized($principal);

        $siteId = $ctx->scope->scopeId;
        $documentId = strtolower($request->documentId);
        $authorId = $principal?->principalId() ?? '';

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

            // Verify persisted cms_references rows match traversal as an exact multiset!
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
        $rows = $this->connection->table('cms_references')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->scope->scopeId)
            ->where('document_id', strtolower($documentId))
            ->where('locale', $locale)
            ->where('revision', $revision)
            ->orderBy('ordinal')
            ->get();

        $key = $sourceKey ?? strtolower($documentId)."/r{$revision}";
        $entries = [];
        foreach ($rows as $row) {
            $locDecoded = json_decode(is_string($row->location ?? null) ? $row->location : '{}', true);
            $entries[] = new ReferenceEntry(
                sourceKey: $key,
                location: $this->stringKeyMap($locDecoded),
                fieldId: is_string($row->field_id ?? null) ? $row->field_id : '',
                kind: is_string($row->kind ?? null) ? $row->kind : '',
                target: is_string($row->target ?? null) ? $row->target : '',
                ordinal: is_int($row->ordinal ?? null) || is_numeric($row->ordinal ?? null) ? (int) $row->ordinal : 0,
            );
        }

        return new ReferenceSet($entries);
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
        if ($revisionMap === []) {
            return [];
        }

        $mapJson = json_encode($revisionMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $rows = $this->connection->select(
            'WITH selected AS (
                SELECT * FROM jsonb_to_recordset(CAST(? AS jsonb))
                    AS x(document_id uuid, locale varchar(16), revision bigint)
            )
            SELECT r.document_id, r.locale, r.revision, r.ordinal, r.location, r.field_id
              FROM cms_references r
              JOIN selected x USING (document_id, locale, revision)
             WHERE r.installation_id = ?
               AND r.site_id = ?
               AND r.kind = ?
               AND r.target = ?
             ORDER BY r.document_id, r.locale, r.ordinal',
            [$mapJson, $ctx->installationId, $ctx->scope->scopeId, $kind, $target],
        );

        $out = [];
        foreach ($rows as $row) {
            if (! $row instanceof stdClass) {
                continue;
            }
            $locDecoded = json_decode(is_string($row->location ?? null) ? $row->location : '{}', true);
            $out[] = [
                'document_id' => is_string($row->document_id ?? null) ? $row->document_id : '',
                'locale' => is_string($row->locale ?? null) ? $row->locale : '',
                'revision' => is_int($row->revision ?? null) || is_numeric($row->revision ?? null) ? (int) $row->revision : 0,
                'ordinal' => is_int($row->ordinal ?? null) || is_numeric($row->ordinal ?? null) ? (int) $row->ordinal : 0,
                'location' => $this->stringKeyMap($locDecoded),
                'field_id' => is_string($row->field_id ?? null) ? $row->field_id : '',
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function stringKeyMap(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
    }

    private function assertAuthorized(?Principal $principal): void
    {
        if ($this->accessChecker instanceof AccessChecker && $principal instanceof Principal && ! $this->accessChecker->allowed($principal, 'cms.document', 'write')) {
            throw new ContentException('forbidden', 403, 'Principal lacks cms.document write permission.');
        }
    }
}
