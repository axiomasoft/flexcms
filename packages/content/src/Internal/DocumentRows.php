<?php

declare(strict_types=1);

namespace Flex\Content\Internal;

use DateTimeImmutable;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\ReferenceEntry;
use Flex\Content\Documents\ReferenceSet;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Documents\StrictJsonDecoder;
use Flex\Content\Exceptions\ContentException;
use Flex\Foundation\Context\ExecutionContext;
use Generator;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Str;
use stdClass;

/**
 * Low-level PostgreSQL repository owned exclusively by CMS Content.
 * Operates over clean-slate cms_documents / cms_document_variants / cms_drafts /
 * cms_revisions / cms_references tables strictly scoped by (installation_id, site_id).
 */
final readonly class DocumentRows implements DocumentRepository
{
    /** Bounds the raw JSON held next to the hydrated revisions. */
    private const int READ_CHUNK = 100;

    public function __construct(
        private ConnectionInterface $connection,
        private StrictJsonDecoder $jsonDecoder = new StrictJsonDecoder,
    ) {}

    /** Writers must acquire locks, persist and commit on the repository's own connection. */
    public function db(): ConnectionInterface
    {
        return $this->connection;
    }

    /** Freeze the cross-document impact set while an editor confirms a shared section change. */
    public function lockSharedSectionImpact(bool $includeRevisions): void
    {
        $this->connection->statement($includeRevisions
            ? 'LOCK TABLE cms_documents, cms_document_variants, cms_drafts, cms_revisions IN SHARE ROW EXCLUSIVE MODE'
            : 'LOCK TABLE cms_documents, cms_document_variants, cms_drafts IN SHARE ROW EXCLUSIVE MODE');
    }

    public function createNode(ExecutionContext $scope, string $nodeId, NodeKind $kind): void
    {
        $existing = $this->findNodeRow($scope, $nodeId);
        if ($existing instanceof stdClass) {
            $existingKind = self::str($existing->kind);
            if ($existingKind !== $kind->value) {
                throw new ContentException('node_kind_conflict', 409, "Node '{$nodeId}' already exists with kind '{$existingKind}'.");
            }

            return;
        }

        $documentId = Str::isUuid($nodeId) ? strtolower($nodeId) : (string) Str::uuid7();
        $now = gmdate('Y-m-d H:i:s.u+00');

        $this->db()->table('cms_documents')->insert([
            'installation_id' => $scope->installationId,
            'site_id' => $scope->scope->scopeId,
            'document_id' => $documentId,
            'handle' => $nodeId,
            'kind' => $kind->value,
            'blueprint_key' => null,
            'parent_id' => null,
            'sort_order' => 0,
            'lock_version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** Transaction-scoped lock also serializes first requests before a document row exists. */
    public function lockCreation(ExecutionContext $scope, string $nodeId): void
    {
        $this->db()->select(
            'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
            [$scope->installationId.'/'.$scope->scope->scopeId.'/'.$nodeId],
        );
    }

    /**
     * Immutable creation intent, deliberately outside the editable document/body and its hashes.
     *
     * @return ?array{author: string, inputHash: string}
     */
    public function creation(ExecutionContext $scope, string $nodeId): ?array
    {
        $doc = $this->findNodeRow($scope, $nodeId);
        if (! $doc instanceof stdClass) {
            return null;
        }

        $row = $this->db()->table('cms_drafts')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
            ->where('document_id', self::str($doc->document_id))
            ->first(['document']);
        if ($row === null) {
            return null;
        }
        $raw = $this->jsonDecoder->decodeObject(self::str($row->document))['_creation'] ?? null;
        if (! is_array($raw)) {
            return null;
        }

        return [
            'author' => self::str($raw['author'] ?? ''),
            'inputHash' => self::str($raw['inputHash'] ?? ''),
        ];
    }

    public function rememberCreation(ExecutionContext $scope, DocumentKey $key, string $author, string $inputHash): void
    {
        if (! $key->scope->equals($scope)) {
            throw new ContentException('site_mismatch', 404, 'Creation scope mismatch.');
        }
        $docId = $this->requireDocumentId($scope, $key->nodeId);
        $changed = $this->db()->update(
            "UPDATE cms_drafts SET document = jsonb_set(document, '{_creation}', CAST(? AS jsonb))
             WHERE installation_id = ? AND site_id = ? AND document_id = ? AND locale = ?
               AND NOT jsonb_exists(document, '_creation')",
            [
                json_encode(['author' => $author, 'inputHash' => $inputHash], JSON_THROW_ON_ERROR),
                $scope->installationId,
                $scope->scope->scopeId,
                $docId,
                $key->locale,
            ],
        );
        if ($changed !== 1) {
            throw new ContentException('idempotency_conflict', 409, 'Creation receipt already exists.');
        }
    }

    /**
     * Navigation needs the current draft or, after discard, the last sealed page.
     * Do not load other locales or calculate workspace paths on every editor interaction.
     *
     * @return iterable<string, PageBody>
     */
    public function navigationPages(ExecutionContext $scope, string $locale): iterable
    {
        $pages = $this->db()->cursor(<<<'SQL'
            SELECT n.handle, COALESCE(d.document, r.document) AS document, r.revision, r.document_hash
            FROM cms_documents n
            LEFT JOIN cms_drafts d
              ON (d.installation_id, d.site_id, d.document_id) = (n.installation_id, n.site_id, n.document_id)
             AND d.locale = ? AND (d.document->'discarded') IS DISTINCT FROM 'true'::jsonb
            LEFT JOIN LATERAL (
                SELECT document, revision, document_hash
                FROM cms_revisions
                WHERE (installation_id, site_id, document_id) = (n.installation_id, n.site_id, n.document_id)
                  AND locale = ? AND d.document_id IS NULL
                ORDER BY revision DESC LIMIT 1
            ) r ON true
            WHERE n.installation_id = ? AND n.site_id = ? AND n.kind = 'page'
              AND (d.document_id IS NOT NULL OR r.revision IS NOT NULL)
              AND NOT EXISTS (
                  SELECT 1 FROM cms_documents other
                  WHERE other.installation_id = n.installation_id AND other.site_id = n.site_id
                    AND other.document_id <> n.document_id AND other.document_id::text = lower(n.handle)
              )
            ORDER BY n.handle
            SQL, [$locale, $locale, $scope->installationId, $scope->scope->scopeId]);

        foreach ($pages as $page) {
            /** @var object{handle: mixed, document: mixed, revision: mixed, document_hash: mixed} $page */
            $handle = self::str($page->handle);
            $document = $page->revision === null
                ? $this->storedDocument($scope, NodeKind::Page, self::str($page->document))
                : $this->verifiedRevision($scope, NodeKind::Page, $page);
            if ($document->body instanceof PageBody) {
                yield $handle => $document->body;
            }
        }
    }

    public function latestPageRevisions(ExecutionContext $scope, bool $sealedOnly = false): array
    {
        $rows = $this->db()->select(
            "SELECT n.handle, d.locale, max(d.revision) AS revision
               FROM cms_documents n
               JOIN (
                   SELECT installation_id, site_id, document_id, locale, 0 AS revision FROM cms_drafts
                   UNION ALL
                   SELECT installation_id, site_id, document_id, locale, revision FROM cms_revisions
               ) d USING (installation_id, site_id, document_id)
              WHERE n.installation_id = ? AND n.site_id = ? AND n.kind = 'page'
              GROUP BY n.handle, d.locale
              ORDER BY n.handle, d.locale",
            [$scope->installationId, $scope->scope->scopeId],
        );

        $revisions = [];
        foreach ($rows as $row) {
            /** @var object{handle: mixed, locale: mixed, revision: mixed} $row */
            $revision = self::int($row->revision);
            if ($revision > 0 || ! $sealedOnly) {
                $revisions[self::str($row->handle)][self::str($row->locale)] = $revision;
            }
        }

        return $revisions;
    }

    /** @return ?array{node_id: string, kind: NodeKind} */
    public function lockNode(ExecutionContext $scope, string $nodeId, ?string $expectedDocumentId = null): ?array
    {
        $row = $this->nodeQuery($scope, $nodeId)->lockForUpdate()->first();
        // A handle can move while the editor waits. Draft versions are local to the document UUID.
        if ($expectedDocumentId !== null && ($row->document_id ?? null) !== $expectedDocumentId) {
            throw new ContentException('hidden', 404, 'Editor is unavailable.');
        }
        if ($row === null) {
            return null;
        }

        return [
            'node_id' => self::str($row->handle),
            'kind' => NodeKind::from(self::str($row->kind)),
        ];
    }

    /** Slot permissions must be checked after both locks. The slot owns its CAS and document read. */
    public function lockSlotHost(DocumentKey $key, string $mountedDocumentId): void
    {
        $scope = $key->scope;
        $this->lockNode($scope, $key->nodeId, $mountedDocumentId);
        $this->db()->table('cms_drafts')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
            ->where('document_id', $mountedDocumentId)
            ->where('locale', $key->locale)
            ->lockForUpdate()
            ->value('version');
    }

    /** @return ?array{node_id: string, kind: NodeKind} */
    public function findNode(ExecutionContext $scope, string $nodeId): ?array
    {
        $row = $this->findNodeRow($scope, $nodeId);
        if (! $row instanceof stdClass) {
            return null;
        }

        return [
            'node_id' => self::str($row->handle),
            'kind' => NodeKind::from(self::str($row->kind)),
        ];
    }

    /**
     * Locks and loads the raw draft row for (S, node_id, locale), including soft-discarded tombstones.
     *
     * @return ?array{
     *     discarded: bool,
     *     document: ?DraftDocument,
     *     version: int,
     *     base_revision: ?int,
     *     author_id: string,
     *     operation_key: string,
     *     input_hash: string
     * }
     */
    public function lockDraftRow(ExecutionContext $scope, DocumentKey $key): ?array
    {
        $row = $this->nodeQuery($scope, $key->nodeId)
            ->join('cms_drafts as d', static function (JoinClause $join) use ($key): void {
                $join->on('d.installation_id', '=', 'cms_documents.installation_id')
                    ->on('d.site_id', '=', 'cms_documents.site_id')
                    ->on('d.document_id', '=', 'cms_documents.document_id')
                    ->where('d.locale', $key->locale);
            })
            ->lock('for update of d')
            ->first(['cms_documents.kind', 'd.*']);

        if ($row === null) {
            return null;
        }

        return $this->hydrateDraftRow($scope, NodeKind::from(self::str($row->kind)), $row);
    }

    /**
     * Locks and loads the current active (non-discarded) draft row for (S, node_id, locale).
     *
     * @return ?array{
     *     discarded: bool,
     *     document: DraftDocument,
     *     version: int,
     *     base_revision: ?int,
     *     author_id: string,
     *     operation_key: string,
     *     input_hash: string
     * }
     */
    public function lockDraft(ExecutionContext $scope, DocumentKey $key): ?array
    {
        $row = $this->lockDraftRow($scope, $key);
        if ($row === null || $row['discarded'] || $row['document'] === null) {
            return null;
        }

        return $row;
    }

    public function readDraft(ExecutionContext $scope, DocumentKey $key): ?DraftDocument
    {
        return $this->readDraftTarget($scope, $key)['draft'] ?? null;
    }

    /** @return ?array{documentId: string, kind: NodeKind, draft: ?DraftDocument} */
    public function readDraftTarget(ExecutionContext $scope, DocumentKey $key): ?array
    {
        // A missing locale or discarded draft must still identify the current owner.
        $row = $this->nodeQuery($scope, $key->nodeId)
            ->leftJoin('cms_drafts as d', static function (JoinClause $join) use ($key): void {
                $join->on('d.installation_id', '=', 'cms_documents.installation_id')
                    ->on('d.site_id', '=', 'cms_documents.site_id')
                    ->on('d.document_id', '=', 'cms_documents.document_id')
                    ->where('d.locale', $key->locale);
            })
            ->first(['cms_documents.document_id as owner_id', 'cms_documents.kind', 'd.*']);
        if ($row === null) {
            return null;
        }

        $kind = NodeKind::from(self::str($row->kind));

        return [
            'documentId' => self::str($row->owner_id),
            'kind' => $kind,
            'draft' => $row->document_id === null ? null : $this->hydrateDraftRow($scope, $kind, $row)['document'],
        ];
    }

    /**
     * Active page drafts by handle and locale. Discarded drafts are absent.
     *
     * @return array<string, array<string, DraftDocument>>
     */
    public function readPageDrafts(ExecutionContext $scope, ?string $locale = null): array
    {
        $rows = $this->db()->table('cms_drafts as d')
            ->join('cms_documents as n', static function (JoinClause $join): void {
                $join->on('n.installation_id', '=', 'd.installation_id')
                    ->on('n.site_id', '=', 'd.site_id')
                    ->on('n.document_id', '=', 'd.document_id');
            })
            ->where('d.installation_id', $scope->installationId)
            ->where('d.site_id', $scope->scope->scopeId)
            ->when($locale !== null, static fn (Builder $query): Builder => $query->where('d.locale', $locale))
            ->where('n.kind', NodeKind::Page->value)
            ->orderBy('n.handle')
            ->get(['n.handle', 'd.*']);

        $drafts = [];
        foreach ($rows as $row) {
            $hydrated = $this->hydrateDraftRow($scope, NodeKind::Page, $row);
            if ($hydrated['document'] !== null) {
                $drafts[self::str($row->handle)][self::str($row->locale)] = $hydrated['document'];
            }
        }

        return $drafts;
    }

    /**
     * Persists a validated DraftDocument using conditional CAS update (or initial insert when no row exists).
     */
    public function save(
        DocumentKey $target,
        DraftDocument $draft,
        string $operationKey,
        string $inputHash,
        string $authorId,
        ?int $lockedVersion,
    ): DraftDocument {
        $scope = $target->scope;
        if (! $draft->key->scope->equals($scope) || $draft->key->locale !== $target->locale) {
            throw new ContentException('site_mismatch', 404, 'Draft does not match the locked target.');
        }

        $docRow = $this->findNodeRow($scope, $target->nodeId);
        if (! $docRow instanceof stdClass
            || ($draft->key->nodeId !== $docRow->handle && strtolower($draft->key->nodeId) !== $docRow->document_id)) {
            throw new ContentException('hidden', 404, 'Draft does not belong to the locked document.');
        }
        $documentId = self::str($docRow->document_id);
        $this->ensureVariant($scope, $documentId, $draft->key->locale, $draft->key->nodeId, $draft->key->nodeId);

        $envelope = $draft->toEnvelopeArray();
        $envelope['documentId'] = $documentId;
        $json = json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if ($lockedVersion === null) {
            $rows = $this->db()->select(
                'INSERT INTO cms_drafts
                    (installation_id, site_id, document_id, locale, base_revision, version, document, author_id, operation_key, input_hash, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, CAST(? AS jsonb), ?, ?, ?, clock_timestamp()) RETURNING version, document',
                [
                    $scope->installationId,
                    $scope->scope->scopeId,
                    $documentId,
                    $draft->key->locale,
                    $draft->baseRevision,
                    $draft->version,
                    $json,
                    $authorId,
                    $operationKey,
                    $inputHash,
                ],
            );
        } else {
            $rows = $this->db()->select(
                'UPDATE cms_drafts
                    SET document = CAST(? AS jsonb) || CASE WHEN jsonb_exists(document, \'_creation\') THEN jsonb_build_object(\'_creation\', document->\'_creation\') ELSE \'{}\'::jsonb END,
                        version = version + 1,
                        base_revision = ?,
                        author_id = ?,
                        operation_key = ?,
                        input_hash = ?,
                        updated_at = clock_timestamp()
                  WHERE installation_id = ?
                    AND site_id = ?
                    AND document_id = ?
                    AND locale = ?
                    AND version = ?
                    AND operation_key <> ?
                  RETURNING version, document',
                [
                    $json,
                    $draft->baseRevision,
                    $authorId,
                    $operationKey,
                    $inputHash,
                    $scope->installationId,
                    $scope->scope->scopeId,
                    $documentId,
                    $draft->key->locale,
                    $lockedVersion,
                    $operationKey,
                ],
            );
        }

        if (count($rows) !== 1) {
            throw new ContentException(
                'stale_draft',
                409,
                'Страница изменена в другой вкладке. Сравните с последней версией.',
                [['field' => $draft->key->nodeId, 'code' => 'version_mismatch']],
            );
        }

        // JSONB can reorder object keys. Build the first receipt from exactly what a retry will read.
        /** @var object{version: mixed, document: mixed} $stored */
        $stored = $rows[0];

        return $this->storedDocument($scope, $draft->kind, self::str($stored->document), self::int($stored->version), $draft->baseRevision);
    }

    private function storedDocument(ExecutionContext $scope, NodeKind $kind, string $json, int $version = 0, ?int $baseRevision = null): DraftDocument
    {
        $data = $this->jsonDecoder->decodeObject($json);
        unset($data['documentId']);

        return DraftDocument::fromEnvelopeArray($scope, $kind, $data, $version, $baseRevision);
    }

    public function discardDraft(
        ExecutionContext $scope,
        DocumentKey $key,
        int $expectedVersion,
        string $authorId,
        string $operationKey,
        string $inputHash,
    ): int {
        $documentId = $this->requireDocumentId($scope, $key->nodeId);

        $tombstone = json_encode([
            'discarded' => true,
            'format' => 1,
            'schemaVersion' => 1,
            'siteId' => $scope->scope->scopeId,
            'documentId' => $documentId,
            'nodeId' => $key->nodeId,
            'locale' => $key->locale,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $rows = $this->db()->select(
            'UPDATE cms_drafts
                SET document = CAST(? AS jsonb) || CASE WHEN jsonb_exists(document, \'_creation\') THEN jsonb_build_object(\'_creation\', document->\'_creation\') ELSE \'{}\'::jsonb END,
                    version = version + 1,
                    base_revision = NULL,
                    author_id = ?,
                    operation_key = ?,
                    input_hash = ?,
                    updated_at = clock_timestamp()
              WHERE installation_id = ?
                AND site_id = ?
                AND document_id = ?
                AND locale = ?
                AND version = ?
                AND COALESCE((document->>\'discarded\')::boolean, false) = false
              RETURNING version',
            [
                $tombstone,
                $authorId,
                $operationKey,
                $inputHash,
                $scope->installationId,
                $scope->scope->scopeId,
                $documentId,
                $key->locale,
                $expectedVersion,
            ],
        );

        if (count($rows) !== 1) {
            throw new ContentException(
                'stale_draft',
                409,
                'Страница изменена в другой вкладке. Сравните с последней версией.',
                [['field' => $key->nodeId, 'code' => 'version_mismatch']],
            );
        }

        /** @var object{version: mixed} $first */
        $first = $rows[0];

        return self::int($first->version);
    }

    /** @return list<string> */
    public function sectionIds(ExecutionContext $scope): array
    {
        $raw = $this->db()->table('cms_documents')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
            ->where('kind', NodeKind::Section->value)
            ->orderBy('handle')
            ->pluck('handle')
            ->all();

        $ids = [];
        foreach ($raw as $id) {
            $ids[] = self::str($id);
        }

        return $ids;
    }

    /**
     * Locks every section document in the site in deterministic handle order in one query.
     * Prevents concurrent reciprocal links from validating against stale section graphs.
     */
    public function lockSections(ExecutionContext $scope): void
    {
        $this->db()->table('cms_documents')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
            ->where('kind', NodeKind::Section->value)
            ->orderBy('handle')
            ->lockForUpdate()
            ->pluck('handle');
    }

    public function latestRevisionNumber(ExecutionContext $scope, DocumentKey $key): int
    {
        $doc = $this->findNodeRow($scope, $key->nodeId);
        if (! $doc instanceof stdClass) {
            return 0;
        }

        $row = $this->db()->selectOne(
            'SELECT revision
               FROM cms_revisions
              WHERE installation_id = ? AND site_id = ? AND document_id = ? AND locale = ?
              ORDER BY revision DESC
              LIMIT 1',
            [$scope->installationId, $scope->scope->scopeId, self::str($doc->document_id), $key->locale],
        );

        if ($row === null) {
            return 0;
        }

        /** @var object{revision: mixed} $row */
        return self::int($row->revision);
    }

    public function latestRevision(ExecutionContext $scope, DocumentKey $key): ?Revision
    {
        $number = $this->latestRevisionNumber($scope, $key);

        return $number === 0 ? null : $this->read($scope, new RevisionKey($key, $number));
    }

    public function append(ExecutionContext $scope, Revision $revision, ReferenceSet $references): void
    {
        $docRow = $this->findNodeRow($scope, $revision->key->document->nodeId);
        if (! $docRow instanceof stdClass) {
            throw new ContentException('hidden', 404, "Document '{$revision->key->document->nodeId}' not found.");
        }
        $documentId = self::str($docRow->document_id);
        $this->ensureVariant($scope, $documentId, $revision->key->document->locale, $revision->key->document->nodeId, $revision->key->document->nodeId);

        $draftView = $revision->toDraftDocument(0);
        $envelope = $draftView->toEnvelopeArray($revision->key->label($revision->kind));
        $envelope['documentId'] = $documentId;
        $json = json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $this->db()->statement(
            'INSERT INTO cms_revisions
                (installation_id, site_id, document_id, locale, revision, format, schema_version, document, author_id, source, document_hash, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb), ?, ?, ?, ?)',
            [
                $scope->installationId,
                $scope->scope->scopeId,
                $documentId,
                $revision->key->document->locale,
                $revision->key->revision,
                $revision->format,
                $revision->schemaVersion,
                $json,
                $revision->authorId,
                $revision->source,
                $revision->documentHash,
                $revision->createdAt->format('Y-m-d H:i:s.uP'),
            ],
        );

        $this->insertReferences($scope, $documentId, $revision->key, $references);
    }

    /**
     * The document as jsonb returns it. Revision hashes depend on this key order, and a document
     * that was not read from a draft can have another one.
     *
     * @param  array<string, mixed>  $envelope
     * @return array<string, mixed>
     */
    public function stored(array $envelope): array
    {
        return $this->jsonDecoder->decodeObject(self::str($this->db()->scalar('SELECT CAST(? AS jsonb)', [json_encode($envelope, JSON_THROW_ON_ERROR)])));
    }

    public function read(ExecutionContext $scope, RevisionKey $key): Revision
    {
        // A left join keeps the two missing-data errors distinct. All parts of the
        // tenant key must match before a revision can be decoded against the node kind.
        $row = $this->nodeQuery($scope, $key->document->nodeId)
            ->leftJoin('cms_revisions as r', static function (JoinClause $join) use ($key): void {
                $join->on('r.installation_id', '=', 'cms_documents.installation_id')
                    ->on('r.site_id', '=', 'cms_documents.site_id')
                    ->on('r.document_id', '=', 'cms_documents.document_id')
                    ->where('r.locale', $key->document->locale)
                    ->where('r.revision', $key->revision);
            })
            ->first(['cms_documents.kind', 'r.*']);
        if ($row === null) {
            throw new ContentException('hidden', 404, "Node '{$key->document->nodeId}' not found.");
        }
        $kind = NodeKind::from(self::str($row->kind));
        if ($row->revision === null) {
            throw new ContentException('hidden', 404, "Revision {$key->revision} not found for '{$key->document->nodeId}'.");
        }

        return $this->hydrateRevision($scope, $key, $kind, $row);
    }

    public function readMany(ExecutionContext $scope, array $revisions): array
    {
        $found = [];
        foreach ($this->revisionRows($scope, 'cms_revisions', $revisions) as [$nodeId, $kind, $row]) {
            $locale = self::str($row->locale ?? null);
            $key = new RevisionKey(new DocumentKey($scope, $nodeId, $locale), self::int($row->revision ?? null));
            $found[$nodeId][$locale] = $this->hydrateRevision($scope, $key, $kind, $row);
        }
        $ordered = [];
        foreach ($revisions as $nodeId => $locales) {
            foreach ($locales as $locale => $revision) {
                // The single read names the missing part: the node or its revision.
                $ordered[$nodeId][$locale] = $found[$nodeId][$locale]
                    ?? $this->read($scope, new RevisionKey(new DocumentKey($scope, "{$nodeId}", $locale), $revision));
            }
        }

        return $ordered;
    }

    public function readReferences(ExecutionContext $scope, array $revisions): array
    {
        $entries = [];
        foreach ($this->revisionRows($scope, 'cms_references', $revisions, 'ordinal') as [$nodeId, $kind, $row]) {
            $locale = self::str($row->locale ?? null);
            $key = new RevisionKey(new DocumentKey($scope, $nodeId, $locale), self::int($row->revision ?? null));
            $entries[$nodeId][$locale][] = new ReferenceEntry(
                sourceKey: $key->sourceKey($kind),
                location: $this->jsonDecoder->decodeObject(self::str($row->location ?? null)),
                fieldId: self::str($row->field_id ?? null),
                kind: self::str($row->kind ?? null),
                target: self::str($row->target ?? null),
                ordinal: self::int($row->ordinal ?? null),
            );
        }
        $sets = [];
        foreach ($revisions as $nodeId => $locales) {
            foreach (array_keys($locales) as $locale) {
                $sets[$nodeId][$locale] = new ReferenceSet($entries[$nodeId][$locale] ?? []);
            }
        }

        return $sets;
    }

    public function handles(ExecutionContext $scope, array $uuids): array
    {
        return $uuids === [] ? [] : array_map(static fn (array $node): string => $node[2], $this->resolveNodes($scope, $uuids));
    }

    /**
     * Two queries per chunk regardless of its size. A node that is absent or ambiguous yields nothing.
     *
     * @param  'cms_revisions'|'cms_references'  $table
     * @param  array<string, array<string, int>>  $revisions
     * @return Generator<int, array{string, NodeKind, stdClass}>
     */
    private function revisionRows(ExecutionContext $scope, string $table, array $revisions, string $order = 'revision'): Generator
    {
        foreach (array_chunk($revisions, self::READ_CHUNK, preserve_keys: true) as $chunk) {
            $nodes = $wanted = [];
            foreach ($this->resolveNodes($scope, array_map(strval(...), array_keys($chunk))) as $nodeId => [$documentId, $kind]) {
                // A handle and the UUID of the same document are two requests for one row.
                $nodes[$documentId][] = ["{$nodeId}", $kind];
                foreach ($chunk[$nodeId] as $locale => $revision) {
                    $wanted[] = ['document_id' => $documentId, 'locale' => $locale, 'revision' => $revision];
                }
            }
            if ($wanted === []) {
                continue;
            }
            $rows = $this->db()->table($table.' as r')
                ->select('r.*')
                ->where('r.installation_id', $scope->installationId)
                ->where('r.site_id', $scope->scope->scopeId)
                ->whereRaw('(r.document_id, r.locale, r.revision) IN (
                    SELECT document_id, locale, revision
                      FROM jsonb_to_recordset(CAST(? AS jsonb)) AS wanted(document_id uuid, locale varchar(16) COLLATE "C", revision bigint)
                )', [json_encode($wanted, JSON_THROW_ON_ERROR)])
                ->orderBy('r.'.$order)
                ->get();
            foreach ($rows as $row) {
                foreach ($nodes[self::str($row->document_id ?? null)] ?? [] as [$nodeId, $kind]) {
                    if (($chunk[$nodeId][self::str($row->locale ?? null)] ?? null) === self::int($row->revision ?? null)) {
                        yield [$nodeId, $kind, $row];
                    }
                }
            }
        }
    }

    /**
     * @param  list<string>  $nodeIds  Handles or document UUIDs.
     * @return array<string, array{string, NodeKind, string}> UUID, kind and handle by the given name.
     */
    private function resolveNodes(ExecutionContext $scope, array $nodeIds): array
    {
        $uuids = array_values(array_filter($nodeIds, Str::isUuid(...)));
        $rows = $this->db()->table('cms_documents')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
            ->where(static fn (Builder $query): Builder => $query->whereIn('handle', $nodeIds)->orWhereIn('document_id', $uuids))
            ->get(['document_id', 'handle', 'kind']);
        $candidates = [];
        foreach ($rows as $row) {
            $id = self::str($row->document_id ?? null);
            $handle = self::str($row->handle ?? null);
            $candidates['id:'.$id][$id] = $candidates['handle:'.$handle][$id] = [$id, NodeKind::from(self::str($row->kind ?? null)), $handle];
        }
        $resolved = [];
        foreach ($nodeIds as $nodeId) {
            $matches = $candidates['handle:'.$nodeId] ?? [];
            if (Str::isUuid($nodeId)) {
                $matches += $candidates['id:'.strtolower($nodeId)] ?? [];
            }
            // Same rule as whereNodeId(): one value must never select between two documents.
            if (count($matches) === 1) {
                $resolved[$nodeId] = array_first($matches);
            }
        }

        return $resolved;
    }

    private function hydrateRevision(ExecutionContext $scope, RevisionKey $key, NodeKind $kind, stdClass $row): Revision
    {
        $document = $this->verifiedRevision($scope, $kind, $row);

        return new Revision(
            key: $key,
            format: self::int($row->format ?? null),
            schemaVersion: self::int($row->schema_version ?? null),
            kind: $kind,
            body: $document->body,
            authorId: self::str($row->author_id ?? null),
            source: self::str($row->source ?? null),
            documentHash: self::str($row->document_hash ?? null),
            createdAt: new DateTimeImmutable(self::str($row->created_at ?? null)),
        );
    }

    private function verifiedRevision(ExecutionContext $scope, NodeKind $kind, object $row): DraftDocument
    {
        /** @var object{revision: mixed, document_hash: mixed, document: mixed} $row */
        $revision = self::int($row->revision);
        $document = $this->storedDocument($scope, $kind, self::str($row->document), baseRevision: $revision);
        $key = new RevisionKey($document->key, $revision);
        if (! hash_equals(self::str($row->document_hash), $document->canonicalHash($key->label($kind)))) {
            throw new ContentException('corrupt_revision', 500, 'Stored revision document_hash mismatch.');
        }

        return $document;
    }

    public function rebuildReferences(ExecutionContext $scope, RevisionKey $key, ReferenceSet $references): void
    {
        $documentId = $this->requireDocumentId($scope, $key->document->nodeId);

        $this->db()->transaction(function () use ($scope, $documentId, $key, $references): void {
            $rev = $this->db()->table('cms_revisions')
                ->where('installation_id', $scope->installationId)
                ->where('site_id', $scope->scope->scopeId)
                ->where('document_id', $documentId)
                ->where('locale', $key->document->locale)
                ->where('revision', $key->revision)
                ->lockForUpdate()
                ->first(['revision']);

            if ($rev === null) {
                throw new ContentException('hidden', 404, "Revision {$key->revision} not found for '{$key->document->nodeId}'.");
            }

            $this->db()->table('cms_references')
                ->where('installation_id', $scope->installationId)
                ->where('site_id', $scope->scope->scopeId)
                ->where('document_id', $documentId)
                ->where('locale', $key->document->locale)
                ->where('revision', $key->revision)
                ->delete();

            $this->insertReferences($scope, $documentId, $key, $references);
        });
    }

    private function findNodeRow(ExecutionContext $scope, string $nodeId): ?stdClass
    {
        return $this->nodeQuery($scope, $nodeId)->first();
    }

    private function nodeQuery(ExecutionContext $scope, string $nodeId): Builder
    {
        $query = $this->db()->table('cms_documents')
            ->where('cms_documents.installation_id', $scope->installationId)
            ->where('cms_documents.site_id', $scope->scope->scopeId);

        return self::whereNodeId($query, $nodeId);
    }

    /** Apply to a site-scoped document query, including the panel's route binding. */
    public static function whereNodeId(Builder $query, string $nodeId): Builder
    {
        if (! Str::isUuid($nodeId)) {
            return $query->where('cms_documents.handle', $nodeId);
        }

        // The editor can receive either form. Picking the first match could write to a different document.
        $id = strtolower($nodeId);

        return $query->where(static function (Builder $nested) use ($id, $nodeId): void {
            $nested->where('cms_documents.document_id', $id)->orWhere('cms_documents.handle', $nodeId);
        })->whereNotExists(static function (Builder $other) use ($id, $nodeId): void {
            $other->from('cms_documents as other')
                ->whereColumn('other.installation_id', 'cms_documents.installation_id')
                ->whereColumn('other.site_id', 'cms_documents.site_id')
                ->whereColumn('other.document_id', '<>', 'cms_documents.document_id')
                ->where(static function (Builder $nested) use ($id, $nodeId): void {
                    $nested->where('other.document_id', $id)->orWhere('other.handle', $nodeId);
                });
        });
    }

    public function requireDocumentId(ExecutionContext $scope, string $nodeId): string
    {
        $doc = $this->findNodeRow($scope, $nodeId);
        if (! $doc instanceof stdClass) {
            throw new ContentException('hidden', 404, "Document '{$nodeId}' not found.");
        }

        return self::str($doc->document_id);
    }

    private function ensureVariant(ExecutionContext $scope, string $documentId, string $locale, string $slug, string $title): void
    {
        $this->db()->statement(
            'INSERT INTO cms_document_variants (installation_id, site_id, document_id, locale, slug, title, seo_meta, custom_attrs, status, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, \'{}\'::jsonb, \'{}\'::jsonb, \'draft\', clock_timestamp())
             ON CONFLICT (installation_id, site_id, document_id, locale) DO NOTHING',
            [$scope->installationId, $scope->scope->scopeId, $documentId, $locale, substr($slug, 0, 191), substr($title, 0, 255)],
        );
    }

    private function insertReferences(ExecutionContext $scope, string $documentId, RevisionKey $key, ReferenceSet $references): void
    {
        if ($references->entries === []) {
            return;
        }

        foreach (array_chunk($references->entries, 200) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb), ?)'));
            $bindings = [];
            foreach ($chunk as $entry) {
                array_push(
                    $bindings,
                    $scope->installationId,
                    $scope->scope->scopeId,
                    $documentId,
                    $key->document->locale,
                    $key->revision,
                    $entry->ordinal,
                    $entry->kind,
                    $entry->target,
                    $entry->locationJson(),
                    $entry->fieldId,
                );
            }
            $this->db()->statement(
                'INSERT INTO cms_references
                    (installation_id, site_id, document_id, locale, revision, ordinal, kind, target, location, field_id)
                 VALUES '.$placeholders,
                $bindings,
            );
        }
    }

    /**
     * @return array{
     *     discarded: bool,
     *     document: ?DraftDocument,
     *     version: int,
     *     base_revision: ?int,
     *     author_id: string,
     *     operation_key: string,
     *     input_hash: string
     * }
     */
    private function hydrateDraftRow(ExecutionContext $scope, NodeKind $kind, object $row): array
    {
        /** @var object{document: mixed, base_revision: mixed, version: mixed, author_id: mixed, operation_key: mixed, input_hash: mixed} $row */
        $decoded = $this->jsonDecoder->decodeObject(self::str($row->document));
        unset($decoded['documentId']);
        $baseRev = $row->base_revision !== null ? self::int($row->base_revision) : null;
        $version = self::int($row->version);

        if (($decoded['discarded'] ?? false) === true) {
            return [
                'discarded' => true,
                'document' => null,
                'version' => $version,
                'base_revision' => $baseRev,
                'author_id' => self::str($row->author_id),
                'operation_key' => self::str($row->operation_key),
                'input_hash' => self::str($row->input_hash),
            ];
        }

        $doc = DraftDocument::fromEnvelopeArray(
            scope: $scope,
            kind: $kind,
            data: $decoded,
            version: $version,
            baseRevision: $baseRev,
        );

        return [
            'discarded' => false,
            'document' => $doc,
            'version' => $version,
            'base_revision' => $baseRev,
            'author_id' => self::str($row->author_id),
            'operation_key' => self::str($row->operation_key),
            'input_hash' => self::str($row->input_hash),
        ];
    }

    private static function str(mixed $value): string
    {
        if (is_string($value) || is_int($value) || is_float($value) || is_bool($value)) {
            return (string) $value;
        }
        throw new ContentException('corrupt_row', 500, 'Expected scalar string column value.');
    }

    private static function int(mixed $value): int
    {
        if (is_int($value) || is_numeric($value)) {
            return (int) $value;
        }
        throw new ContentException('corrupt_row', 500, 'Expected integer column value.');
    }
}
