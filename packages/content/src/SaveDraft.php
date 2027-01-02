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
use Flex\Content\Editing\PageSeoPatch;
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

/** Checks access before opening the transaction and again before locking any document. */
final readonly class SaveDraft
{
    public function __construct(
        private DocumentRows $rows,
        private ContentAuthorizer $authorizer,
        private AccessChecker $accessChecker,
        private ?ValidateDocument $validateDocument = null,
        private ?PageDraftMapper $mapper = null,
        private ?BlockRegistry $registry = null,
        private CollectReferences $collectReferences = new CollectReferences,
    ) {}

    public static function forConnection(ConnectionInterface $connection, AccessChecker $accessChecker): self
    {
        return new self(
            rows: new DocumentRows($connection),
            authorizer: new ContentAuthorizer($accessChecker),
            accessChecker: $accessChecker,
        );
    }

    /**
     * Raw-JSON draft save implementing CAS + short replay memory +
     * round-trip preservation of unknown fields, null, false, 0, and [].
     */
    public function saveDocument(
        ExecutionContext $ctx,
        DocumentDraftPatch|PageSeoPatch $patch,
        Principal $principal,
    ): DocumentDraftReceipt {
        return (new RawDraftPersistence($this->rows->db(), $this->accessChecker))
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

        $this->authorizer->assertAllowed($scope, $viewer, 'write', $patch->nodeId);

        return $this->rows->db()->transaction(function () use (
            $scope, $viewer, $patch, $initialDocument, $lockedValuesByInstance,
            $sharedSections, $themeDefaultsByBlock, $validateDocument, $mapper,
        ): DraftReceipt {
            $kind = $this->lockTarget($scope, $patch);

            $key = new DocumentKey($scope, $patch->nodeId, $patch->locale);
            $row = $this->rows->lockDraftRow($scope, $key);
            // A writer may have waited for either lock while access was revoked. Replays need the same rights.
            $author = $this->authorizer->assertAllowed($scope, $viewer, 'write', $patch->nodeId);
            $this->authorizeChanges($scope, $viewer, $kind, $patch);
            $current = $row['document'] ?? null;
            $inputHash = $patch->canonicalInputHash($initialDocument);

            // A retry predates the new version and must not revalidate mutable section values.
            if ($row !== null && $row['operation_key'] === $patch->operationKey) {
                if ($current === null || $row['author_id'] !== $author->principalId() || ! hash_equals($row['input_hash'], $inputHash)) {
                    throw new ContentException(
                        'idempotency_conflict',
                        409,
                        'Operation key already used with different payload or author.',
                        [['field' => 'operationKey', 'code' => 'idempotency_conflict']],
                    );
                }

                return $this->receipt($key, $current, $patch->operationKey, $inputHash, replayed: true);
            }

            // Editors see no draft after discard. CAS still advances from the tombstone version.
            if ($patch->expectedVersion !== ($current->version ?? 0)) {
                throw new ContentException(
                    'stale_draft',
                    409,
                    'Страница изменена в другой вкладке. Сравните с последней версией.',
                    [['field' => $this->conflictField($patch), 'code' => 'version_mismatch']],
                );
            }
            if ($current === null) {
                if (! $initialDocument instanceof DraftDocument) {
                    throw new ContentException('missing_initial_document', 422, 'Initial draft document is required when version is 0.');
                }
                $this->assertInitialDocumentMatchesTarget($scope, $key, $kind, $initialDocument);
            }

            $base = $current ?? $initialDocument;
            $this->assertSchemaRefMatchesDocument($patch, $base);
            $sections = $this->resolveSharedSectionsForPatch($scope, $viewer, $patch, $base, $sharedSections);
            if ($row !== null && $current !== null && $patch->isEmpty()) {
                $validateDocument->handle($scope, $viewer, $current, $sections, $lockedValuesByInstance, $themeDefaultsByBlock);

                return $this->receipt($key, $current, $row['operation_key'], $row['input_hash']);
            }

            $patched = $patch->externalInput
                ? $mapper->applyExternalPatch($base, $patch, $lockedValuesByInstance, $sections)
                : $mapper->applyPatch($base, $patch, $lockedValuesByInstance, $sections);
            $this->assertNewSectionBindingsCompatible($base, $patched, $sections);
            $next = $patched->withBody($patched->body, ($row['version'] ?? 0) + 1);
            $this->assertNavigationTargets($scope, $viewer, $base, $next);
            $validateDocument->handle($scope, $viewer, $next, $sections, $lockedValuesByInstance, $themeDefaultsByBlock);
            if ($next->body instanceof SectionBody && $this->rows->latestRevisionNumber($scope, $key) === 0) {
                $this->validateUnsealedSection($validateDocument, $viewer, $next, $lockedValuesByInstance, $themeDefaultsByBlock);
            }

            $stored = $this->rows->save(
                $key, $next, $patch->operationKey, $inputHash, $author->principalId(), $row['version'] ?? null,
            );

            return $this->receipt($key, $stored, $patch->operationKey, $inputHash);
        });
    }

    private function lockTarget(ExecutionContext $scope, DraftPatch $patch): NodeKind
    {
        $nodeId = $patch->nodeId;
        // Section graph writers lock the site's section nodes in PK order, so
        // concurrent reciprocal links cannot both validate against the old graph.
        if (($this->rows->findNode($scope, $nodeId)['kind'] ?? null) === NodeKind::Section) {
            foreach ($this->rows->sectionIds($scope) as $sectionId) {
                $this->rows->lockNode($scope, $sectionId);
            }
        }
        $node = $this->rows->lockNode($scope, $nodeId, $patch->expectedDocumentId);
        if ($node === null) {
            throw new ContentException('hidden', 404, "Node '{$nodeId}' not found in site.");
        }

        return $node['kind'];
    }

    private function authorizeChanges(ExecutionContext $scope, Principal $viewer, NodeKind $kind, DraftPatch $patch): void
    {
        if ($kind === NodeKind::Section) {
            $this->authorizer->assertAllowed($scope, $viewer, 'section_write', $patch->nodeId);
        }

        foreach ($patch->operations as $op) {
            if (isset($op['fieldId']) && is_string($op['fieldId'])) {
                $this->authorizer->assertAllowed($scope, $viewer, 'write', $patch->nodeId, $op['fieldId']);
            }
            if (($op['op'] ?? '') === 'set_section_values' && is_array($op['values'] ?? null)) {
                foreach (array_keys($op['values']) as $field) {
                    if (is_string($field)) {
                        $this->authorizer->assertAllowed($scope, $viewer, 'write', $patch->nodeId, $field);
                    }
                }
            }
        }
    }

    private function assertNavigationTargets(ExecutionContext $scope, Principal $viewer, DraftDocument $baseDoc, DraftDocument $nextDoc): void
    {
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
            $targetKey = new DocumentKey($scope, $target, $nextDoc->key->locale);
            if (($this->rows->findNode($scope, $target)['kind'] ?? null) !== NodeKind::Page) {
                throw new ContentException('hidden', 404, 'Navigation target is not an available page.');
            }
            if (! $this->rows->readDraft($scope, $targetKey) instanceof DraftDocument && $this->rows->latestRevisionNumber($scope, $targetKey) === 0) {
                throw new ContentException('hidden', 404, 'Navigation target is not available in this language.');
            }
        }
    }

    /**
     * Readers of an unsealed section prefer sealed dependencies. The write graph follows active drafts.
     *
     * @param  array<string, array<string, mixed>>  $lockedValuesByInstance
     * @param  array<string, array<string, mixed>>  $themeDefaultsByBlock
     */
    private function validateUnsealedSection(
        ValidateDocument $validator,
        Principal $viewer,
        DraftDocument $section,
        array $lockedValuesByInstance,
        array $themeDefaultsByBlock,
    ): void {
        $scope = $section->key->scope;
        $preset = $section->body instanceof SectionBody ? ($section->body->values['preset'] ?? null) : null;
        $readSections = $preset === null ? [] : (new SharedSections($this->rows, $this->authorizer))->require(
            $scope, $viewer, $section->key->locale, $preset, forWrite: true, activeDrafts: false,
        );
        $validator->handle($scope, $viewer, $section, $readSections, $lockedValuesByInstance, $themeDefaultsByBlock);
    }

    private function receipt(DocumentKey $key, DraftDocument $document, string $operationKey, string $inputHash, bool $replayed = false): DraftReceipt
    {
        $accepted = new ValidatedDocument($document, $document->canonicalHash());

        return new DraftReceipt(
            nodeId: $key->nodeId,
            locale: $key->locale,
            version: $document->version,
            baseRevision: $document->baseRevision,
            operationKey: $operationKey,
            inputHash: $inputHash,
            documentHash: $accepted->canonicalHash,
            replayed: $replayed,
            references: $this->collectReferences->handle($key->scope, $accepted),
        );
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
        ?string $expectedDocumentId = null,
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

        $discard = function () use ($scope, $viewer, $key, $expectedVersion, $opKey, $inputHash, $expectedDocumentId): int {
            $node = $this->rows->lockNode($scope, $key->nodeId, $expectedDocumentId);
            if ($node === null) {
                throw new ContentException('hidden', 404, "Node '{$key->nodeId}' not found in site.");
            }
            $lockedRow = $this->rows->lockDraftRow($scope, $key);
            $principal = $this->authorizer->assertAllowed($scope, $viewer, 'write', $key->nodeId);
            $authorId = $principal->principalId();

            if ($node['kind'] === NodeKind::Section) {
                $this->authorizer->assertAllowed($scope, $viewer, 'section_write', $key->nodeId);
            }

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

        return $this->rows->db()->transaction($discard);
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
