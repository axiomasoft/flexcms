<?php

declare(strict_types=1);

namespace Flex\Content\Documents;

use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * Read-only reader for derived `cms_references` rows and release-scoped incoming references.
 */
final readonly class ReferenceReader
{
    public function __construct(
        private ConnectionInterface $connection,
    ) {}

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
}
