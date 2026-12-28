<?php

declare(strict_types=1);

namespace FlexCMS\Content\Internal;

use DateTimeImmutable;
use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\ReferenceEntry;
use FlexCMS\Content\Documents\ReferenceSet;
use FlexCMS\Content\Documents\Revision;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\StrictJsonDecoder;
use FlexCMS\Content\Editing\DraftReceipt;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Sites\SiteScope;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Low-level PostgreSQL repository owned exclusively by CMS Content.
 * Every query is strictly scoped by (installation_id, site_id) from a verified SiteScope.
 * Direct access from Blade or foreign packages is forbidden.
 */
final class DocumentRows implements DocumentRepository
{
    public function __construct(
        private readonly ?ConnectionInterface $connection = null,
        private readonly StrictJsonDecoder $jsonDecoder = new StrictJsonDecoder,
    ) {}

    private function db(): ConnectionInterface
    {
        return $this->connection ?? DB::connection();
    }

    public function createNode(SiteScope $scope, string $nodeId, NodeKind $kind): void
    {
        $existing = $this->db()->table('cms_nodes')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->where('node_id', $nodeId)
            ->first();

        if ($existing !== null) {
            $existingKind = self::str($existing->kind);
            if ($existingKind !== $kind->value) {
                throw new ContentException('node_kind_conflict', 409, "Node '{$nodeId}' already exists with kind '{$existingKind}'.");
            }

            return;
        }

        $this->db()->table('cms_nodes')->insert([
            'installation_id' => $scope->installationId,
            'site_id' => $scope->siteId,
            'node_id' => $nodeId,
            'kind' => $kind->value,
        ]);
    }

    /** Transaction-scoped lock also serializes first requests before a node row exists. */
    public function lockCreation(SiteScope $scope, string $nodeId): void
    {
        $this->db()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
            [$scope->installationId.'/'.$scope->siteId.'/'.$nodeId]);
    }

    /**
     * Immutable creation intent, deliberately outside the editable document/body and its hashes.
     *
     * @return ?array{author: string, inputHash: string}
     */
    public function creation(SiteScope $scope, string $nodeId): ?array
    {
        $row = $this->db()->table('cms_drafts')->where($scope->key()->columns())->where('node_id', $nodeId)->first(['document']);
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

    public function rememberCreation(SiteScope $scope, DocumentKey $key, string $author, string $inputHash): void
    {
        if (! $key->scope->equals($scope)) {
            throw new ContentException('site_mismatch', 404, 'Creation scope mismatch.');
        }
        $changed = $this->db()->update(
            "UPDATE cms_drafts SET document = jsonb_set(document, '{_creation}', CAST(? AS jsonb))
             WHERE installation_id = ? AND site_id = ? AND node_id = ? AND locale = ?
               AND NOT jsonb_exists(document, '_creation')",
            [json_encode(['author' => $author, 'inputHash' => $inputHash], JSON_THROW_ON_ERROR),
                $scope->installationId, $scope->siteId, $key->nodeId, $key->locale]);
        if ($changed !== 1) {
            throw new ContentException('idempotency_conflict', 409, 'Creation receipt already exists.');
        }
    }

    /** @return list<DocumentKey> */
    public function pageKeys(SiteScope $scope): array
    {
        $keys = $this->db()->select(
            "SELECT DISTINCT n.node_id, d.locale FROM cms_nodes n JOIN (
                SELECT installation_id, site_id, node_id, locale FROM cms_drafts
                UNION SELECT installation_id, site_id, node_id, locale FROM cms_revisions
            ) d USING (installation_id, site_id, node_id)
            WHERE n.installation_id = ? AND n.site_id = ? AND n.kind = 'page' ORDER BY n.node_id, d.locale",
            [$scope->installationId, $scope->siteId]);

        $result = [];
        foreach ($keys as $row) {
            /** @var object{node_id: mixed, locale: mixed} $row */
            $result[] = new DocumentKey($scope, self::str($row->node_id), self::str($row->locale));
        }

        return $result;
    }

    /** @return ?array{node_id: string, kind: NodeKind} */
    public function lockNode(SiteScope $scope, string $nodeId): ?array
    {
        $row = $this->db()->table('cms_nodes')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->where('node_id', $nodeId)
            ->lockForUpdate()
            ->first();

        if ($row === null) {
            return null;
        }

        return [
            'node_id' => self::str($row->node_id),
            'kind' => NodeKind::from(self::str($row->kind)),
        ];
    }

    /** @return ?array{node_id: string, kind: NodeKind} */
    public function findNode(SiteScope $scope, string $nodeId): ?array
    {
        $row = $this->db()->table('cms_nodes')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->where('node_id', $nodeId)
            ->first();

        if ($row === null) {
            return null;
        }

        return [
            'node_id' => self::str($row->node_id),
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
    public function lockDraftRow(SiteScope $scope, DocumentKey $key): ?array
    {
        $node = $this->findNode($scope, $key->nodeId);
        if ($node === null) {
            return null;
        }

        $row = $this->db()->table('cms_drafts')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->where('node_id', $key->nodeId)
            ->where('locale', $key->locale)
            ->lockForUpdate()
            ->first();

        if ($row === null) {
            return null;
        }

        return $this->hydrateDraftRow($scope, $node['kind'], $row);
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
    public function lockDraft(SiteScope $scope, DocumentKey $key): ?array
    {
        $row = $this->lockDraftRow($scope, $key);
        if ($row === null || $row['discarded'] || $row['document'] === null) {
            return null;
        }

        return $row;
    }

    public function readDraft(SiteScope $scope, DocumentKey $key): ?DraftDocument
    {
        $node = $this->findNode($scope, $key->nodeId);
        if ($node === null) {
            return null;
        }

        $row = $this->db()->table('cms_drafts')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->where('node_id', $key->nodeId)
            ->where('locale', $key->locale)
            ->first();

        if ($row === null) {
            return null;
        }

        $hydrated = $this->hydrateDraftRow($scope, $node['kind'], $row);
        if ($hydrated['discarded']) {
            return null;
        }

        return $hydrated['document'];
    }

    /**
     * Reads all active (non-discarded) page drafts for a site/locale (used by ImpactPreview in EditPage).
     *
     * @return list<DraftDocument>
     */
    public function readActivePageDrafts(SiteScope $scope, string $locale = 'ru'): array
    {
        $rows = $this->db()->table('cms_drafts as d')
            ->join('cms_nodes as n', static function (JoinClause $join): void {
                $join->on('n.installation_id', '=', 'd.installation_id')
                    ->on('n.site_id', '=', 'd.site_id')
                    ->on('n.node_id', '=', 'd.node_id');
            })
            ->where('d.installation_id', $scope->installationId)
            ->where('d.site_id', $scope->siteId)
            ->where('d.locale', $locale)
            ->where('n.kind', NodeKind::Page->value)
            ->orderBy('d.node_id')
            ->get(['d.*']);

        $docs = [];
        foreach ($rows as $row) {
            $hydrated = $this->hydrateDraftRow($scope, NodeKind::Page, $row);
            if (! $hydrated['discarded'] && $hydrated['document'] !== null) {
                $docs[] = $hydrated['document'];
            }
        }

        return $docs;
    }

    /**
     * Persists a validated DraftDocument using conditional CAS update (or initial insert when no row exists).
     * When recreating a draft over a soft-discarded tombstone row, $existingRowVersion carries the tombstone's
     * version so version continues monotonically (version + 1) and stale tabs from prior lifecycles cannot apply.
     */
    public function save(
        SiteScope $scope,
        DraftDocument $draft,
        DraftReceipt $receipt,
        string $authorId,
        int $expectedVersion,
        ?int $existingRowVersion = null,
    ): int {
        if (! $draft->key->scope->equals($scope)) {
            throw new ContentException('site_mismatch', 404, 'DraftDocument scope does not match SiteScope.');
        }

        $json = $draft->canonicalJson();

        if ($expectedVersion === 0 && $existingRowVersion === null) {
            $this->db()->statement(
                'INSERT INTO cms_drafts
                    (installation_id, site_id, node_id, locale, base_revision, version, document, author_id, operation_key, input_hash, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, CAST(? AS jsonb), ?, ?, ?, clock_timestamp())',
                [
                    $scope->installationId,
                    $scope->siteId,
                    $draft->key->nodeId,
                    $draft->key->locale,
                    $draft->baseRevision,
                    $receipt->version,
                    $json,
                    $authorId,
                    $receipt->operationKey,
                    $receipt->inputHash,
                ],
            );

            return $receipt->version;
        }

        $casVersion = $existingRowVersion ?? $expectedVersion;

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
                AND node_id = ?
                AND locale = ?
                AND version = ?
                AND operation_key <> ?
              RETURNING version',
            [
                $json,
                $draft->baseRevision,
                $authorId,
                $receipt->operationKey,
                $receipt->inputHash,
                $scope->installationId,
                $scope->siteId,
                $draft->key->nodeId,
                $draft->key->locale,
                $casVersion,
                $receipt->operationKey,
            ],
        );

        if (count($rows) !== 1) {
            throw new ContentException(
                'stale_draft',
                409,
                'Страница изменена в другой вкладке. Сравните с последней версией.',
                [['field' => $draft->key->nodeId, 'code' => 'version_mismatch']],
            );
        }

        /** @var object{version: mixed} $first */
        $first = $rows[0];

        return self::int($first->version);
    }

    /**
     * Soft-discards an active draft row using optimistic concurrency (expectedVersion) so:
     * 1. A stale discard from an old tab (e.g. d1 over d2) fails with 409 stale_draft without deleting d2.
     * 2. Version advances monotonically (version + 1) with a discarded tombstone marker in JSONB,
     *    so recreating a draft continues at version + 2 and stale tabs from prior lifecycles stay rejected.
     */
    public function discardDraft(
        SiteScope $scope,
        DocumentKey $key,
        int $expectedVersion,
        string $authorId,
        string $operationKey,
        string $inputHash,
    ): int {
        $tombstone = json_encode([
            'discarded' => true,
            'format' => 1,
            'schemaVersion' => 1,
            'siteId' => $scope->siteId,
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
                AND node_id = ?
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
                $scope->siteId,
                $key->nodeId,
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
    public function sectionIds(SiteScope $scope): array
    {
        $raw = $this->db()->table('cms_nodes')->where($scope->key()->columns())
            ->where('kind', NodeKind::Section->value)->orderBy('node_id')->pluck('node_id')->all();

        $ids = [];
        foreach ($raw as $id) {
            $ids[] = self::str($id);
        }

        return $ids;
    }

    public function latestRevisionNumber(SiteScope $scope, DocumentKey $key): int
    {
        $row = $this->db()->selectOne(
            'SELECT revision
               FROM cms_revisions
              WHERE installation_id = ? AND site_id = ? AND node_id = ? AND locale = ?
              ORDER BY revision DESC
              LIMIT 1',
            [$scope->installationId, $scope->siteId, $key->nodeId, $key->locale],
        );

        if ($row === null) {
            return 0;
        }

        /** @var object{revision: mixed} $row */
        return self::int($row->revision);
    }

    /**
     * Atomically appends an immutable Revision and its derived ReferenceSet inside the active transaction.
     */
    public function append(SiteScope $scope, Revision $revision, ReferenceSet $references): void
    {
        $draftView = $revision->toDraftDocument(0);
        $json = $draftView->canonicalJson($revision->key->label($revision->kind));

        $this->db()->statement(
            'INSERT INTO cms_revisions
                (installation_id, site_id, node_id, locale, revision, format, schema_version, document, author_id, source, document_hash, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb), ?, ?, ?, ?)',
            [
                $scope->installationId,
                $scope->siteId,
                $revision->key->document->nodeId,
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

        $this->insertReferences($scope, $revision->key, $references);
    }

    public function read(SiteScope $scope, RevisionKey $key): Revision
    {
        $node = $this->findNode($scope, $key->document->nodeId);
        if ($node === null) {
            throw new ContentException('hidden', 404, "Node '{$key->document->nodeId}' not found.");
        }

        $row = $this->db()->table('cms_revisions')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->where('node_id', $key->document->nodeId)
            ->where('locale', $key->document->locale)
            ->where('revision', $key->revision)
            ->first();

        if ($row === null) {
            throw new ContentException('hidden', 404, "Revision {$key->revision} not found for '{$key->document->nodeId}'.");
        }

        $decoded = $this->jsonDecoder->decodeObject(self::str($row->document));
        $revisionNum = self::int($row->revision);
        $documentHash = self::str($row->document_hash);
        $draftDoc = DraftDocument::fromEnvelopeArray(
            scope: $scope,
            kind: $node['kind'],
            data: $decoded,
            version: 0,
            baseRevision: $revisionNum,
        );

        $expectedHash = $draftDoc->canonicalHash($key->label($node['kind']));
        if (! hash_equals($documentHash, $expectedHash)) {
            throw new ContentException('corrupt_revision', 500, 'Stored revision document_hash mismatch.');
        }

        return new Revision(
            key: $key,
            format: self::int($row->format),
            schemaVersion: self::int($row->schema_version),
            kind: $node['kind'],
            body: $draftDoc->body,
            authorId: self::str($row->author_id),
            source: self::str($row->source),
            documentHash: $documentHash,
            createdAt: new DateTimeImmutable(self::str($row->created_at)),
        );
    }

    public function readReferences(SiteScope $scope, RevisionKey $key, NodeKind $kind = NodeKind::Page): ReferenceSet
    {
        $rows = $this->db()->table('cms_references')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->where('node_id', $key->document->nodeId)
            ->where('locale', $key->document->locale)
            ->where('revision', $key->revision)
            ->orderBy('ordinal')
            ->get();

        $entries = [];
        $sourceKey = $key->sourceKey($kind);
        foreach ($rows as $row) {
            $loc = $this->jsonDecoder->decodeObject(self::str($row->location));
            $entries[] = new ReferenceEntry(
                sourceKey: $sourceKey,
                location: $loc,
                fieldId: self::str($row->field_id),
                kind: self::str($row->kind),
                target: self::str($row->target),
                ordinal: self::int($row->ordinal),
            );
        }

        return new ReferenceSet($entries);
    }

    /**
     * Atomically rebuilds only derived cms_references rows for an existing immutable revision.
     * Always executes inside a PostgreSQL transaction (or savepoint when nested) while holding
     * FOR UPDATE lock on the target cms_revisions row so concurrent rebuilds serialize and any
     * insert failure rolls back the DELETE cleanly without partial reference loss.
     */
    public function rebuildReferences(SiteScope $scope, RevisionKey $key, ReferenceSet $references): void
    {
        $this->db()->transaction(function () use ($scope, $key, $references): void {
            $rev = $this->db()->table('cms_revisions')
                ->where('installation_id', $scope->installationId)
                ->where('site_id', $scope->siteId)
                ->where('node_id', $key->document->nodeId)
                ->where('locale', $key->document->locale)
                ->where('revision', $key->revision)
                ->lockForUpdate()
                ->first(['revision']);

            if ($rev === null) {
                throw new ContentException('hidden', 404, "Revision {$key->revision} not found for '{$key->document->nodeId}'.");
            }

            $this->db()->table('cms_references')
                ->where('installation_id', $scope->installationId)
                ->where('site_id', $scope->siteId)
                ->where('node_id', $key->document->nodeId)
                ->where('locale', $key->document->locale)
                ->where('revision', $key->revision)
                ->delete();

            $this->insertReferences($scope, $key, $references);
        });
    }

    /**
     * Queries incoming references for a specific revision map (exact query from 03-content-publication.md).
     * Never mixes references from historical unselected revisions (e.g. r7 vs r8).
     *
     * @param  list<array{node_id: string, locale: string, revision: int}>  $revisionMap
     * @return list<array{node_id: string, locale: string, revision: int, ordinal: int, location: array<string, mixed>, field_id: string}>
     */
    public function incomingReferences(SiteScope $scope, string $kind, string $target, array $revisionMap): array
    {
        $mapJson = json_encode($revisionMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $rows = $this->db()->select(
            'WITH selected AS (
                SELECT * FROM jsonb_to_recordset(CAST(? AS jsonb))
                    AS x(node_id varchar(96), locale varchar(16), revision bigint)
            )
            SELECT r.node_id, r.locale, r.revision, r.ordinal, r.location, r.field_id
              FROM cms_references r
              JOIN selected x USING (node_id, locale, revision)
             WHERE r.installation_id = ?
               AND r.site_id = ?
               AND r.kind = ?
               AND r.target = ?
             ORDER BY r.node_id, r.locale, r.ordinal',
            [$mapJson, $scope->installationId, $scope->siteId, $kind, $target],
        );

        $out = [];
        foreach ($rows as $row) {
            /** @var object{node_id: mixed, locale: mixed, revision: mixed, ordinal: mixed, location: mixed, field_id: mixed} $row */
            $out[] = [
                'node_id' => self::str($row->node_id),
                'locale' => self::str($row->locale),
                'revision' => self::int($row->revision),
                'ordinal' => self::int($row->ordinal),
                'location' => $this->jsonDecoder->decodeObject(self::str($row->location)),
                'field_id' => self::str($row->field_id),
            ];
        }

        return $out;
    }

    private function insertReferences(SiteScope $scope, RevisionKey $key, ReferenceSet $references): void
    {
        foreach ($references->entries as $entry) {
            $this->db()->statement(
                'INSERT INTO cms_references
                    (installation_id, site_id, node_id, locale, revision, ordinal, kind, target, location, field_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb), ?)',
                [
                    $scope->installationId,
                    $scope->siteId,
                    $key->document->nodeId,
                    $key->document->locale,
                    $key->revision,
                    $entry->ordinal,
                    $entry->kind,
                    $entry->target,
                    $entry->locationJson(),
                    $entry->fieldId,
                ],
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
    private function hydrateDraftRow(SiteScope $scope, NodeKind $kind, object $row): array
    {
        /** @var object{document: mixed, base_revision: mixed, version: mixed, author_id: mixed, operation_key: mixed, input_hash: mixed} $row */
        $decoded = $this->jsonDecoder->decodeObject(self::str($row->document));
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
