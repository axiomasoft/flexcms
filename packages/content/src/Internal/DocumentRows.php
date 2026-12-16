<?php

declare(strict_types=1);

namespace FlexCMS\Content\Internal;

use DateTimeImmutable;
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
use Illuminate\Support\Facades\DB;

/**
 * Low-level PostgreSQL repository owned exclusively by CMS Content.
 * Every query is strictly scoped by (installation_id, site_id) from a verified SiteScope.
 * Direct access from Blade or foreign packages is forbidden.
 */
final class DocumentRows
{
    public function __construct(
        private readonly ?ConnectionInterface $connection = null,
        private readonly StrictJsonDecoder $jsonDecoder = new StrictJsonDecoder(),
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
            if ($existing->kind !== $kind->value) {
                throw new ContentException('node_kind_conflict', 409, "Node '{$nodeId}' already exists with kind '{$existing->kind}'.");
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
            'node_id' => (string) $row->node_id,
            'kind' => NodeKind::from((string) $row->kind),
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
            'node_id' => (string) $row->node_id,
            'kind' => NodeKind::from((string) $row->kind),
        ];
    }

    /**
     * Locks and loads the current draft row for (S, node_id, locale).
     *
     * @return ?array{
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

        return $this->hydrateDraftRow($scope, $node['kind'], $row)['document'];
    }

    /**
     * Persists a validated DraftDocument using conditional CAS update (or initial insert when expectedVersion === 0).
     */
    public function save(
        SiteScope $scope,
        DraftDocument $draft,
        DraftReceipt $receipt,
        string $authorId,
        int $expectedVersion,
    ): int {
        $json = $draft->canonicalJson();

        if ($expectedVersion === 0) {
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

        $rows = $this->db()->select(
            'UPDATE cms_drafts
                SET document = CAST(? AS jsonb),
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
                $expectedVersion,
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

        return (int) $rows[0]->version;
    }

    public function discardDraft(SiteScope $scope, DocumentKey $key): bool
    {
        $deleted = $this->db()->table('cms_drafts')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->where('node_id', $key->nodeId)
            ->where('locale', $key->locale)
            ->delete();

        return $deleted > 0;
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

        return $row !== null ? (int) $row->revision : 0;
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

        $decoded = $this->jsonDecoder->decodeObject((string) $row->document);
        $draftDoc = DraftDocument::fromEnvelopeArray(
            scope: $scope,
            kind: $node['kind'],
            data: $decoded,
            version: 0,
            baseRevision: (int) $row->revision,
        );

        $expectedHash = $draftDoc->canonicalHash($key->label($node['kind']));
        if (!hash_equals((string) $row->document_hash, $expectedHash)) {
            throw new ContentException('corrupt_revision', 500, 'Stored revision document_hash mismatch.');
        }

        return new Revision(
            key: $key,
            format: (int) $row->format,
            schemaVersion: (int) $row->schema_version,
            kind: $node['kind'],
            body: $draftDoc->body,
            authorId: (string) $row->author_id,
            source: (string) $row->source,
            documentHash: (string) $row->document_hash,
            createdAt: new DateTimeImmutable((string) $row->created_at),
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
            $loc = $this->jsonDecoder->decodeObject((string) $row->location);
            $entries[] = new ReferenceEntry(
                sourceKey: $sourceKey,
                location: $loc,
                fieldId: (string) $row->field_id,
                kind: (string) $row->kind,
                target: (string) $row->target,
                ordinal: (int) $row->ordinal,
            );
        }

        return new ReferenceSet($entries);
    }

    /**
     * Rebuilds only derived cms_references rows for an existing immutable revision inside a transaction.
     */
    public function rebuildReferences(SiteScope $scope, RevisionKey $key, ReferenceSet $references): void
    {
        $this->db()->table('cms_references')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->where('node_id', $key->document->nodeId)
            ->where('locale', $key->document->locale)
            ->where('revision', $key->revision)
            ->delete();

        $this->insertReferences($scope, $key, $references);
    }

    /**
     * Queries incoming references for a specific revision map (exact query from 03-content-publication.md).
     * Never mixes references from historical unselected revisions (e.g. r7 vs r8).
     *
     * @param list<array{node_id: string, locale: string, revision: int}> $revisionMap
     * @return list<array{node_id: string, locale: string, revision: int, ordinal: int, location: array<string, mixed>, field_id: string}>
     */
    public function incomingReferences(SiteScope $scope, string $kind, string $target, array $revisionMap): array
    {
        $mapJson = json_encode(array_values($revisionMap), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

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
            $out[] = [
                'node_id' => (string) $row->node_id,
                'locale' => (string) $row->locale,
                'revision' => (int) $row->revision,
                'ordinal' => (int) $row->ordinal,
                'location' => $this->jsonDecoder->decodeObject((string) $row->location),
                'field_id' => (string) $row->field_id,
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
     *     document: DraftDocument,
     *     version: int,
     *     base_revision: ?int,
     *     author_id: string,
     *     operation_key: string,
     *     input_hash: string
     * }
     */
    private function hydrateDraftRow(SiteScope $scope, NodeKind $kind, object $row): array
    {
        $decoded = $this->jsonDecoder->decodeObject((string) $row->document);
        $baseRev = $row->base_revision !== null ? (int) $row->base_revision : null;
        $version = (int) $row->version;

        $doc = DraftDocument::fromEnvelopeArray(
            scope: $scope,
            kind: $kind,
            data: $decoded,
            version: $version,
            baseRevision: $baseRev,
        );

        return [
            'document' => $doc,
            'version' => $version,
            'base_revision' => $baseRev,
            'author_id' => (string) $row->author_id,
            'operation_key' => (string) $row->operation_key,
            'input_hash' => (string) $row->input_hash,
        ];
    }
}
