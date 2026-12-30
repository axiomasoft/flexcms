<?php

declare(strict_types=1);

namespace FlexCMS\Content\Editing;

use FlexCMS\Access\Contracts\AccessChecker;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * Clean-slate v2 draft saver implementing K07 CAS + short replay memory +
 * round-trip preservation of unknown fields, null, false, 0, and [].
 */
final readonly class SaveDraft
{
    public function __construct(
        private ConnectionInterface $connection,
        private ?AccessChecker $accessChecker = null,
    ) {}

    public function handle(
        ExecutionContext $ctx,
        DocumentDraftPatch $patch,
        ?Principal $principal = null,
    ): DocumentDraftReceipt {
        $this->assertAuthorized($principal);

        if ($patch->operationKey === '') {
            throw new ContentException('invalid_operation_key', 422, 'operation_key must be non-empty.');
        }

        $authorId = $this->authorId($principal);
        $inputHash = $patch->inputHash();
        $siteId = $ctx->scope->scopeId;
        $documentId = strtolower($patch->documentId);

        /** @var DocumentDraftReceipt $receipt */
        $receipt = $this->connection->transaction(function () use ($ctx, $principal, $siteId, $documentId, $patch, $authorId, $inputHash): DocumentDraftReceipt {
            $this->assertAuthorized($principal);

            // Initial creation when expectedVersion === 0
            if ($patch->expectedVersion === 0) {
                $existing = $this->connection->table('cms_drafts')
                    ->where('installation_id', $ctx->installationId)
                    ->where('site_id', $siteId)
                    ->where('document_id', $documentId)
                    ->where('locale', $patch->locale)
                    ->lockForUpdate()
                    ->first();

                if ($existing instanceof stdClass) {
                    return $this->resolveZeroRows($existing, $patch, $authorId, $inputHash);
                }

                $merged = $this->mergeDocument([], $patch);
                $merged['documentId'] = $documentId;
                $merged['locale'] = $patch->locale;
                $docJson = json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $docHash = hash('sha256', $docJson);

                $this->connection->statement(
                    'INSERT INTO cms_drafts
                        (installation_id, site_id, document_id, locale, base_revision, version, document, author_id, operation_key, input_hash, updated_at)
                     VALUES (?, ?, ?, ?, ?, 1, CAST(? AS jsonb), ?, ?, ?, clock_timestamp())',
                    [
                        $ctx->installationId,
                        $siteId,
                        $documentId,
                        $patch->locale,
                        $patch->baseRevision,
                        $docJson,
                        $authorId,
                        $patch->operationKey,
                        $inputHash,
                    ],
                );

                return new DocumentDraftReceipt(
                    documentId: $documentId,
                    locale: $patch->locale,
                    version: 1,
                    baseRevision: $patch->baseRevision,
                    operationKey: $patch->operationKey,
                    inputHash: $inputHash,
                    documentHash: $docHash,
                    replayed: false,
                    document: $merged,
                );
            }

            // Load current stored document inside transaction so unknown fields are preserved on merge
            $current = $this->connection->table('cms_drafts')
                ->where('installation_id', $ctx->installationId)
                ->where('site_id', $siteId)
                ->where('document_id', $documentId)
                ->where('locale', $patch->locale)
                ->lockForUpdate()
                ->first();

            if (! $current instanceof stdClass) {
                throw new ContentException('version_conflict', 409, "Draft not found for '{$documentId}/{$patch->locale}'.");
            }

            $existingDoc = $this->decodeDocument($current->document ?? '{}');
            $merged = $this->mergeDocument($existingDoc, $patch);
            $merged['documentId'] = $documentId;
            $merged['locale'] = $patch->locale;
            $docJson = json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $docHash = hash('sha256', $docJson);

            // Re-verify authorization before CAS update
            $this->assertAuthorized($principal);

            // Exact K07 CAS SQL
            $updatedRows = $this->connection->select(
                'UPDATE cms_drafts
                    SET document = CAST(? AS jsonb),
                        version = version + 1,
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
                  RETURNING version',
                [
                    $docJson,
                    $authorId,
                    $patch->operationKey,
                    $inputHash,
                    $ctx->installationId,
                    $siteId,
                    $documentId,
                    $patch->locale,
                    $patch->expectedVersion,
                    $patch->operationKey,
                ],
            );

            if (count($updatedRows) === 0) {
                $reread = $this->connection->table('cms_drafts')
                    ->where('installation_id', $ctx->installationId)
                    ->where('site_id', $siteId)
                    ->where('document_id', $documentId)
                    ->where('locale', $patch->locale)
                    ->lockForUpdate()
                    ->first();

                $this->assertAuthorized($principal);

                if (! $reread instanceof stdClass) {
                    throw new ContentException('version_conflict', 409, 'Draft disappeared during CAS update.');
                }

                return $this->resolveZeroRows($reread, $patch, $authorId, $inputHash);
            }

            /** @var object{version: mixed} $row */
            $row = $updatedRows[0];
            $newVersion = is_int($row->version) || is_numeric($row->version) ? (int) $row->version : ($patch->expectedVersion + 1);

            return new DocumentDraftReceipt(
                documentId: $documentId,
                locale: $patch->locale,
                version: $newVersion,
                baseRevision: is_int($current->base_revision ?? null) || is_numeric($current->base_revision ?? null) ? (int) $current->base_revision : null,
                operationKey: $patch->operationKey,
                inputHash: $inputHash,
                documentHash: $docHash,
                replayed: false,
                document: $merged,
            );
        });

        return $receipt;
    }

    private function resolveZeroRows(
        stdClass $row,
        DocumentDraftPatch $patch,
        string $authorId,
        string $inputHash,
    ): DocumentDraftReceipt {
        $storedOpKey = is_string($row->operation_key ?? null) ? $row->operation_key : '';
        $storedAuthor = is_string($row->author_id ?? null) ? $row->author_id : '';
        $storedHash = is_string($row->input_hash ?? null) ? $row->input_hash : '';
        $storedVersion = is_int($row->version ?? null) || is_numeric($row->version ?? null) ? (int) $row->version : 0;
        $storedDoc = $this->decodeDocument($row->document ?? '{}');
        $docJson = json_encode($storedDoc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if ($storedOpKey === $patch->operationKey) {
            if ($storedAuthor === $authorId && hash_equals($storedHash, $inputHash)) {
                return new DocumentDraftReceipt(
                    documentId: strtolower($patch->documentId),
                    locale: $patch->locale,
                    version: $storedVersion,
                    baseRevision: is_int($row->base_revision ?? null) || is_numeric($row->base_revision ?? null) ? (int) $row->base_revision : null,
                    operationKey: $storedOpKey,
                    inputHash: $storedHash,
                    documentHash: hash('sha256', $docJson),
                    replayed: true,
                    document: $storedDoc,
                );
            }

            throw new ContentException(
                'idempotency_conflict',
                409,
                "Operation key '{$patch->operationKey}' was already used with a different payload or author.",
            );
        }

        throw new ContentException(
            'version_conflict',
            409,
            "Expected draft version {$patch->expectedVersion}, but current version is {$storedVersion}.",
        );
    }

    /**
     * Merges patch onto existing document preserving unknown fields, explicit null, false, 0, and [].
     * Keys in $patch->resetFields are removed entirely.
     *
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>
     */
    private function mergeDocument(array $existing, DocumentDraftPatch $patch): array
    {
        $merged = $existing;

        foreach ($patch->patch as $key => $value) {
            $merged[$key] = $value;
        }

        foreach ($patch->resetFields as $fieldToReset) {
            unset($merged[$fieldToReset]);
        }

        return $merged;
    }

    /** @return array<string, mixed> */
    private function decodeDocument(mixed $raw): array
    {
        if (is_array($raw)) {
            return $this->ensureStringKeys($raw);
        }
        if (! is_string($raw) || $raw === '') {
            return [];
        }
        /** @var mixed $decoded */
        $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $this->ensureStringKeys($decoded) : [];
    }

    /**
     * @param  array<mixed>  $data
     * @return array<string, mixed>
     */
    private function ensureStringKeys(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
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

    private function authorId(?Principal $principal): string
    {
        $id = $principal?->principalId() ?? '';
        if ($id !== '') {
            return $id;
        }

        return '00000000-0000-7000-8000-000000000000';
    }
}
