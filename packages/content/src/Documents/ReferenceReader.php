<?php

declare(strict_types=1);

namespace Flex\Content\Documents;

use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;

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
