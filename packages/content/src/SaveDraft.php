<?php

declare(strict_types=1);

namespace Flex\Content;

use Flex\Access\Contracts\AccessChecker;
use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\MenuBody;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\PageBody;
use Flex\Content\Documents\Placement;
use Flex\Content\Documents\SectionBody;
use Flex\Content\Documents\Slot;
use Flex\Content\Documents\ValidatedDocument;
use Flex\Content\Documents\ValidateDocument;
use Flex\Content\Editing\BlockPalette;
use Flex\Content\Editing\DocumentDraftPatch;
use Flex\Content\Editing\DocumentDraftReceipt;
use Flex\Content\Editing\DraftPatch;
use Flex\Content\Editing\DraftReceipt;
use Flex\Content\Editing\PageDraftMapper;
use Flex\Content\Editing\SharedSections;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Internal\ContentAuthorizer;
use Flex\Content\Internal\DocumentRows;
use Flex\Content\Internal\RawDraftPersistence;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Exceptions\BlockReleaseUnavailableException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Atomic, idempotent, optimistic-concurrency draft saver owned by CMS Content.
 *
 * Guarantees:
 * - Authorization & scope verified before AND inside transaction after shared role/user locks.
 * - Runs inside CoreX WorkScopeRunner so scp_tickets never leak.
 * - Exact replay of the latest operation_key (same author + same input_hash) returns the existing version
 *   BEFORE expectedVersion comparison, preventing duplicate blocks on network retry.
 * - Different payload under the same operation_key fails with 409 idempotency_conflict.
 * - Stale expectedVersion from another tab fails with 409 stale_draft without overwriting newer draft.
 * - Never mutates cms_references of already-sealed revisions (e.g. published r8).
 */
final class SaveDraft
{
    public function __construct(
        private readonly DocumentRows $rows,
        private readonly ContentAuthorizer $authorizer,
        private readonly AccessChecker $accessChecker,
        private readonly ?ValidateDocument $validateDocument = null,
        private readonly ?PageDraftMapper $mapper = null,
        private readonly ?BlockRegistry $registry = null,
        private readonly CollectReferences $collectReferences = new CollectReferences,
        private readonly ?ConnectionInterface $connection = null,
    ) {}

    public static function forConnection(ConnectionInterface $connection, AccessChecker $accessChecker): self
    {
        return new self(
            rows: new DocumentRows($connection),
            authorizer: new ContentAuthorizer($accessChecker),
            accessChecker: $accessChecker,
            connection: $connection,
        );
    }

    /**
     * Raw-JSON draft save implementing K07 CAS + short replay memory +
     * round-trip preservation of unknown fields, null, false, 0, and [].
     */
    public function saveDocument(
        ExecutionContext $ctx,
        DocumentDraftPatch $patch,
        Principal $principal,
    ): DocumentDraftReceipt {
        return (new RawDraftPersistence($this->connection ?? DB::connection(), $this->accessChecker))
            ->save($ctx, $patch, $principal);
    }

    /**
     * @param  array<string, array<string, mixed>>  $lockedValuesByInstance
     * @param  array<string, array<string, mixed>>  $sharedSections
     * @param  array<string, array<string, mixed>>  $themeDefaultsByBlock
     */
    public function handle(
        ExecutionContext $scope,
        Principal $viewer,
        DraftPatch $patch,
        ?DraftDocument $initialDocument = null,
        array $lockedValuesByInstance = [],
        array $sharedSections = [],
        array $themeDefaultsByBlock = [],
    ): DraftReceipt {
        if (! $this->validateDocument instanceof ValidateDocument || ! $this->mapper instanceof PageDraftMapper || ! $this->registry instanceof BlockRegistry) {
            throw BlockReleaseUnavailableException::missing();
        }
        $validateDocument = $this->validateDocument;
        $mapper = $this->mapper;

        // 1. Pre-check authorization & scope BEFORE touching payload details or DB state.
        $this->authorizer->assertAllowed($scope, $viewer, 'write', $patch->nodeId);

        $write = function () use (
            $scope,
            $viewer,
            $patch,
            $initialDocument,
            $lockedValuesByInstance,
            $sharedSections,
            $themeDefaultsByBlock,
            $validateDocument,
            $mapper,
        ): DraftReceipt {
            // 2. Re-verify authorization inside transaction.
            $principal = $this->authorizer->assertAllowed($scope, $viewer, 'write', $patch->nodeId);
            $authorId = $principal->principalId();

            // Section graph writers lock the site's section nodes in PK order, so
            // concurrent reciprocal links cannot both validate against the old graph.
            if (($this->rows->findNode($scope, $patch->nodeId)['kind'] ?? null) === NodeKind::Section) {
                foreach ($this->rows->sectionIds($scope) as $sectionId) {
                    $this->rows->lockNode($scope, $sectionId);
                }
            }
            // 4. Lock cms_nodes then cms_drafts in canonical PK order.
            $node = $this->rows->lockNode($scope, $patch->nodeId);
            if ($node === null) {
                throw new ContentException('hidden', 404, "Node '{$patch->nodeId}' not found in site.");
            }
            if ($node['kind'] === NodeKind::Section) {
                $this->authorizer->assertAllowed($scope, $viewer, 'section_write', $patch->nodeId);
            }

            // Validate field-level permissions for every field touched by patch operations.
            foreach ($patch->operations as $op) {
                if (isset($op['fieldId']) && is_string($op['fieldId'])) {
                    $this->authorizer->assertAllowed($scope, $viewer, 'write', $patch->nodeId, $op['fieldId']);
                }
                if (($op['op'] ?? '') === 'set_section_values' && is_array($op['values'] ?? null)) {
                    foreach (array_keys($op['values']) as $sfk) {
                        if (is_string($sfk)) {
                            $this->authorizer->assertAllowed($scope, $viewer, 'write', $patch->nodeId, $sfk);
                        }
                    }
                }
            }

            $docKey = new DocumentKey($scope, $patch->nodeId, $patch->locale);
            $lockedRow = $this->rows->lockDraftRow($scope, $docKey);
            $inputHash = $patch->canonicalInputHash($initialDocument);

            // 5. Exact replay check BEFORE version comparison!
            if ($lockedRow !== null && $lockedRow['operation_key'] === $patch->operationKey) {
                if (! $lockedRow['discarded'] && $lockedRow['document'] !== null && $lockedRow['author_id'] === $authorId && hash_equals($lockedRow['input_hash'], $inputHash)) {
                    // The receipt describes the accepted stored document. Revalidating
                    // against mutable section values would change or reject an exact replay.
                    $validatedExisting = new ValidatedDocument(
                        $lockedRow['document'], $lockedRow['document']->canonicalHash(),
                    );
                    $refs = $this->collectReferences->handle($scope, $validatedExisting);

                    return new DraftReceipt(
                        nodeId: $docKey->nodeId,
                        locale: $docKey->locale,
                        version: $lockedRow['version'],
                        baseRevision: $lockedRow['base_revision'],
                        operationKey: $lockedRow['operation_key'],
                        inputHash: $lockedRow['input_hash'],
                        documentHash: $validatedExisting->canonicalHash,
                        replayed: true,
                        references: $refs,
                    );
                }

                throw new ContentException(
                    'idempotency_conflict',
                    409,
                    'Operation key already used with different payload or author.',
                    [['field' => 'operationKey', 'code' => 'idempotency_conflict']],
                );
            }

            $hasActiveDraft = $lockedRow !== null && ! $lockedRow['discarded'] && $lockedRow['document'] !== null;
            $existingRowVersion = null;

            // 6. Optimistic concurrency check (expectedVersion) & initialDocument identity verification.
            if (! $hasActiveDraft) {
                if ($patch->expectedVersion !== 0) {
                    throw new ContentException(
                        'stale_draft',
                        409,
                        'Страница изменена в другой вкладке. Сравните с последней версией.',
                        [['field' => $this->conflictField($patch), 'code' => 'version_mismatch']],
                    );
                }
                if (! $initialDocument instanceof DraftDocument) {
                    throw new ContentException('missing_initial_document', 422, 'Initial draft document is required when version is 0.');
                }
                $this->assertInitialDocumentMatchesTarget($scope, $docKey, $node['kind'], $initialDocument);
                $baseDoc = $initialDocument;
                if ($lockedRow !== null && $lockedRow['discarded']) {
                    $existingRowVersion = $lockedRow['version'];
                    $nextVersion = $lockedRow['version'] + 1;
                } else {
                    $nextVersion = 1;
                }
            } else {
                if ($lockedRow['version'] !== $patch->expectedVersion) {
                    throw new ContentException(
                        'stale_draft',
                        409,
                        'Страница изменена в другой вкладке. Сравните с последней версией.',
                        [['field' => $this->conflictField($patch), 'code' => 'version_mismatch']],
                    );
                }
                $baseDoc = $lockedRow['document'];
                $nextVersion = $lockedRow['version'] + 1;
            }

            // 7. Verify schemaRef matches release or the exact block schemaRef of every touched placement.
            $this->assertSchemaRefMatchesDocument($patch, $baseDoc);

            $resolvedSharedSections = $this->resolveSharedSectionsForPatch($scope, $viewer, $patch, $baseDoc, $sharedSections);

            // 8. Empty operations on an EXISTING active draft is a no-op: do NOT increment version or write!
            if ($hasActiveDraft && $patch->isEmpty()) {
                $validatedExisting = $validateDocument->handle(
                    $scope,
                    $viewer,
                    $baseDoc,
                    $resolvedSharedSections,
                    $lockedValuesByInstance,
                    $themeDefaultsByBlock,
                );
                $refs = $this->collectReferences->handle($scope, $validatedExisting);

                return new DraftReceipt(
                    nodeId: $docKey->nodeId,
                    locale: $docKey->locale,
                    version: $lockedRow['version'],
                    baseRevision: $lockedRow['base_revision'],
                    operationKey: $lockedRow['operation_key'],
                    inputHash: $lockedRow['input_hash'],
                    documentHash: $validatedExisting->canonicalHash,
                    replayed: false,
                    references: $refs,
                );
            }

            // 9. Apply operations onto server's locked document by ID (never blind replace) and validate.
            $patched = $patch->externalInput
                ? $mapper->applyExternalPatch($baseDoc, $patch, $lockedValuesByInstance, $resolvedSharedSections)
                : $mapper->applyPatch($baseDoc, $patch, $lockedValuesByInstance, $resolvedSharedSections);
            $this->assertNewSectionBindingsCompatible($baseDoc, $patched, $resolvedSharedSections);
            $nextDoc = $patched->withBody($patched->body, $nextVersion);
            // UI choices are advisory; verify ID targets again at the write boundary.
            $targets = [];
            if ($nextDoc->body instanceof PageBody && $baseDoc->body instanceof PageBody
                && $nextDoc->body->parentId !== $baseDoc->body->parentId
                && $nextDoc->body->parentId !== null) {
                $targets[] = $nextDoc->body->parentId;
            }
            if ($nextDoc->body instanceof MenuBody) {
                foreach ($nextDoc->body->items as $item) {
                    if ($item->targetNodeId !== null) {
                        $targets[] = $item->targetNodeId;
                    }
                }
            }
            foreach (array_unique($targets) as $target) {
                $this->authorizer->assertAllowed($scope, $viewer, 'read', $target);
                $this->authorizer->assertAllowed($scope, $viewer, 'preview', $target);
                $targetKey = new DocumentKey($scope, $target, $patch->locale);
                if (($this->rows->findNode($scope, $target)['kind'] ?? null) !== NodeKind::Page) {
                    throw new ContentException('hidden', 404, 'Navigation target is not an available page.');
                }
                if (! $this->rows->readDraft($scope, $targetKey) instanceof DraftDocument && $this->rows->latestRevisionNumber($scope, $targetKey) === 0) {
                    throw new ContentException('hidden', 404, 'Navigation target is not available in this language.');
                }
            }

            $validated = $validateDocument->handle(
                $scope,
                $viewer,
                $nextDoc,
                $resolvedSharedSections,
                $lockedValuesByInstance,
                $themeDefaultsByBlock,
            );
            // An unsealed section becomes visible to readers immediately. Check
            // that graph separately: its dependencies prefer sealed revisions,
            // whereas the write graph above must still follow active drafts.
            if ($nextDoc->body instanceof SectionBody && $this->rows->latestRevisionNumber($scope, $docKey) === 0) {
                $readSections = [];
                if (isset($nextDoc->body->values['preset'])) {
                    $readSections = (new SharedSections($this->rows, $this->authorizer))->require(
                        $scope, $viewer, $docKey->locale, $nextDoc->body->values['preset'],
                        forWrite: true, activeDrafts: false,
                    );
                }
                $validateDocument->handle(
                    $scope,
                    $viewer,
                    $nextDoc,
                    $readSections,
                    $lockedValuesByInstance,
                    $themeDefaultsByBlock,
                );
            }
            $refs = $this->collectReferences->handle($scope, $validated);

            $provisionalReceipt = new DraftReceipt(
                nodeId: $docKey->nodeId,
                locale: $docKey->locale,
                version: $nextVersion,
                baseRevision: $nextDoc->baseRevision,
                operationKey: $patch->operationKey,
                inputHash: $inputHash,
                documentHash: $validated->canonicalHash,
                replayed: false,
                references: $refs,
            );

            $savedVersion = $this->rows->save(
                scope: $scope,
                draft: $nextDoc,
                receipt: $provisionalReceipt,
                authorId: $authorId,
                expectedVersion: $patch->expectedVersion,
                existingRowVersion: $existingRowVersion,
            );

            return new DraftReceipt(
                nodeId: $docKey->nodeId,
                locale: $docKey->locale,
                version: $savedVersion,
                baseRevision: $nextDoc->baseRevision,
                operationKey: $patch->operationKey,
                inputHash: $inputHash,
                documentHash: $validated->canonicalHash,
                replayed: false,
                references: $refs,
            );
        };

        return DB::transaction($write);
    }

    /**
     * Atomically soft-discards an unconfirmed draft under the same authorization & row locks as SaveDraft::handle().
     * Requires expectedVersion so a stale tab (e.g. d1) cannot discard a newer draft (e.g. d2),
     * and advances version monotonically so recreating a draft cannot reuse prior version numbers.
     */
    public function discardDraft(
        ExecutionContext $scope,
        Principal $viewer,
        DocumentKey $key,
        int $expectedVersion,
        ?string $operationKey = null,
    ): int {
        if (! $key->scope->equals($scope)) {
            throw new ContentException('site_mismatch', 404, 'DocumentKey scope does not match ExecutionContext.');
        }
        if ($expectedVersion < 1) {
            throw new ContentException('invalid_expected_version', 422, 'discardDraft requires expectedVersion >= 1.');
        }

        $this->authorizer->assertAllowed($scope, $viewer, 'write', $key->nodeId);

        $opKey = ($operationKey !== null && $operationKey !== '')
            ? $operationKey
            : 'discard-'.bin2hex(random_bytes(8));
        $inputHash = hash('sha256', json_encode([
            'op' => 'discard_draft',
            'nodeId' => $key->nodeId,
            'locale' => $key->locale,
            'expectedVersion' => $expectedVersion,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $discard = function () use ($scope, $viewer, $key, $expectedVersion, $opKey, $inputHash): int {
            $principal = $this->authorizer->assertAllowed($scope, $viewer, 'write', $key->nodeId);
            $authorId = $principal->principalId();

            $node = $this->rows->lockNode($scope, $key->nodeId);
            if ($node === null) {
                throw new ContentException('hidden', 404, "Node '{$key->nodeId}' not found in site.");
            }
            if ($node['kind'] === NodeKind::Section) {
                $this->authorizer->assertAllowed($scope, $viewer, 'section_write', $key->nodeId);
            }

            $lockedRow = $this->rows->lockDraftRow($scope, $key);
            if ($lockedRow === null) {
                throw new ContentException(
                    'stale_draft',
                    409,
                    'Черновик отсутствует или уже изменён.',
                    [['field' => $key->nodeId, 'code' => 'version_mismatch']],
                );
            }

            if ($lockedRow['operation_key'] === $opKey) {
                if ($lockedRow['discarded'] && $lockedRow['author_id'] === $authorId && hash_equals($lockedRow['input_hash'], $inputHash)) {
                    return $lockedRow['version'];
                }
                throw new ContentException(
                    'idempotency_conflict',
                    409,
                    'Operation key already used with different payload or author.',
                    [['field' => 'operationKey', 'code' => 'idempotency_conflict']],
                );
            }

            if ($lockedRow['discarded'] || $lockedRow['version'] !== $expectedVersion) {
                throw new ContentException(
                    'stale_draft',
                    409,
                    'Страница изменена в другой вкладке. Сравните с последней версией.',
                    [['field' => $key->nodeId, 'code' => 'version_mismatch']],
                );
            }

            return $this->rows->discardDraft($scope, $key, $expectedVersion, $authorId, $opKey, $inputHash);
        };

        return DB::transaction($discard);
    }

    private function assertInitialDocumentMatchesTarget(
        ExecutionContext $scope,
        DocumentKey $expectedKey,
        NodeKind $expectedKind,
        DraftDocument $initialDocument,
    ): void {
        if (! $initialDocument->key->scope->equals($scope)) {
            throw new ContentException('site_mismatch', 404, 'Initial document scope does not match SiteScope.');
        }
        if ($initialDocument->key->nodeId !== $expectedKey->nodeId || $initialDocument->key->locale !== $expectedKey->locale) {
            throw new ContentException(
                'document_key_mismatch',
                422,
                "Initial document key '{$initialDocument->key->nodeId}/{$initialDocument->key->locale}' does not match command target '{$expectedKey->nodeId}/{$expectedKey->locale}'.",
                [['field' => 'nodeId', 'code' => 'document_key_mismatch']],
            );
        }
        if ($initialDocument->kind !== $expectedKind) {
            throw new ContentException(
                'node_kind_mismatch',
                422,
                "Initial document kind '{$initialDocument->kind->value}' does not match node kind '{$expectedKind->value}'.",
                [['field' => 'kind', 'code' => 'node_kind_mismatch']],
            );
        }
        if ($initialDocument->version !== 0) {
            throw new ContentException(
                'invalid_initial_document_version',
                422,
                "Initial document version must be 0, got {$initialDocument->version}.",
                [['field' => 'version', 'code' => 'invalid_initial_document_version']],
            );
        }
    }

    private function assertSchemaRefMatchesDocument(DraftPatch $patch, DraftDocument $baseDoc): void
    {
        if (! $this->registry instanceof BlockRegistry) {
            throw BlockReleaseUnavailableException::missing();
        }
        if ($patch->schemaRef === $this->registry->releaseId || $patch->schemaRef === $this->registry->baseRelease) {
            return;
        }

        $matchedBlockKey = null;
        foreach ($this->registry->blocks as $spec) {
            if ($spec->schemaRef === $patch->schemaRef || $spec->key === $patch->schemaRef) {
                $matchedBlockKey = $spec->key;
                break;
            }
        }

        if ($matchedBlockKey === null) {
            throw new ContentException(
                'unknown_schema',
                422,
                "Unknown schemaRef '{$patch->schemaRef}'.",
                [['field' => 'schemaRef', 'code' => 'unknown_schema']],
            );
        }

        if (! $baseDoc->body instanceof PageBody) {
            return;
        }

        $placementsById = $this->indexPlacements($baseDoc->body->slots);
        foreach ($patch->operations as $op) {
            $opType = (string) ($op['op'] ?? '');
            if ($opType === 'add') {
                $blockType = (string) ($op['type'] ?? '');
                if ($blockType !== $matchedBlockKey) {
                    throw new ContentException(
                        'schema_ref_mismatch',
                        422,
                        "schemaRef '{$patch->schemaRef}' does not match added block type '{$blockType}'.",
                        [['field' => 'schemaRef', 'code' => 'schema_ref_mismatch']],
                    );
                }

                continue;
            }
            $targetId = $opType === 'copy'
                ? (isset($op['sourceInstance']) && is_string($op['sourceInstance']) ? $op['sourceInstance'] : null)
                : (isset($op['instance']) && is_string($op['instance']) ? $op['instance'] : null);
            if ($targetId !== null && isset($placementsById[$targetId])) {
                $actualType = $placementsById[$targetId]->type;
                if ($actualType !== $matchedBlockKey) {
                    throw new ContentException(
                        'schema_ref_mismatch',
                        422,
                        "schemaRef '{$patch->schemaRef}' does not match block type '{$actualType}' for placement '{$targetId}'.",
                        [['field' => 'schemaRef', 'code' => 'schema_ref_mismatch']],
                    );
                }
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $sharedSections
     * @return array<string, array<string, mixed>>
     */
    private function resolveSharedSectionsForPatch(
        ExecutionContext $scope,
        Principal $viewer,
        DraftPatch $patch,
        DraftDocument $baseDoc,
        array $sharedSections,
    ): array {
        $resolved = $sharedSections;
        $required = [];
        $optional = [];
        if ($baseDoc->body instanceof PageBody) {
            foreach ($this->indexPlacements($baseDoc->body->slots) as $placement) {
                if ($placement->preset !== null) {
                    $optional[] = $placement->preset;
                }
            }
        } elseif ($baseDoc->body instanceof SectionBody && isset($baseDoc->body->values['preset'])) {
            $required[] = $baseDoc->body->values['preset'];
        }
        foreach ($patch->operations as $op) {
            if (($op['op'] ?? '') === 'add' && isset($op['preset'])) {
                $required[] = $op['preset'];
            }
            if (($op['op'] ?? '') === 'set_section_field' && ($op['fieldId'] ?? '') === 'preset') {
                $required[] = $op['value'] ?? null;
            }
            if (($op['op'] ?? '') === 'set_section_values' && isset($op['values']['preset'])) {
                $required[] = $op['values']['preset'];
            }
        }
        $reader = new SharedSections($this->rows, $this->authorizer);
        foreach ([...$optional, ...$required] as $id) {
            if (! is_string($id) || $id === '') {
                throw new ContentException('invalid_preset', 422, 'Section reference must be a non-empty string.');
            }
            // W1 server documents can reference a local section node before its body exists.
            // Preserve that explicit context port, but never accept a foreign/missing node.
            // Every new selection must resolve a real same-site section document.
            if (! in_array($id, $required, true)) {
                $node = $this->rows->findNode($scope, $id);
                if ($node === null || $node['kind'] !== NodeKind::Section) {
                    throw new ContentException('unknown_section', 422, 'Section is unavailable in this site.');
                }
                $key = new DocumentKey($scope, $id, $baseDoc->key->locale);
                if ($this->rows->latestRevisionNumber($scope, $key) === 0 && ! $this->rows->readDraft($scope, $key) instanceof DraftDocument) {
                    continue;
                }
            }
            $resolved = array_replace($resolved, $reader->require($scope, $viewer, $baseDoc->key->locale, $id, forWrite: true, activeDrafts: $baseDoc->body instanceof SectionBody));
        }

        return $resolved;
    }

    /** @param array<string, array<string, mixed>> $sections */
    private function assertNewSectionBindingsCompatible(DraftDocument $base, DraftDocument $next, array $sections): void
    {
        if (! $this->registry instanceof BlockRegistry || ! $this->validateDocument instanceof ValidateDocument) {
            throw BlockReleaseUnavailableException::missing();
        }
        if (! $next->body instanceof PageBody) {
            return;
        }
        $existing = $base->body instanceof PageBody ? $this->indexPlacements($base->body->slots) : [];
        $palette = new BlockPalette($this->registry);
        foreach ($this->indexPlacements($next->body->slots) as $id => $placement) {
            if ($placement->preset === null || (isset($existing[$id]) && $existing[$id]->preset === $placement->preset)) {
                continue;
            }
            // A copy retains its source's existing binding; it is not a new selection.
            $sourceId = $placement->origin['copiedFrom'] ?? null;
            if (is_string($sourceId) && isset($existing[$sourceId])
                && $existing[$sourceId]->type === $placement->type
                && $existing[$sourceId]->preset === $placement->preset) {
                continue;
            }
            $schema = $this->validateDocument->blockSchema($placement->type);
            $values = $sections[$placement->preset]['values'] ?? [];
            if (! $palette->compatible($schema, $values)) {
                throw new ContentException('incompatible_section', 422, 'Section is incompatible with this block.');
            }
        }
    }

    /**
     * @param  array<string, Slot>  $slots
     * @return array<string, Placement>
     */
    private function indexPlacements(array $slots): array
    {
        $index = [];
        foreach ($slots as $slot) {
            foreach ($slot->placements as $p) {
                $index[$p->instance] = $p;
                if ($p->slots !== []) {
                    $index += $this->indexPlacements($p->slots);
                }
            }
        }

        return $index;
    }

    private function conflictField(DraftPatch $patch): string
    {
        $first = $patch->operations[0] ?? null;
        if (is_array($first) && is_string($first['instance'] ?? null) && is_string($first['fieldId'] ?? null)) {
            return "{$first['instance']}.{$first['fieldId']}";
        }

        return $patch->nodeId;
    }
}
