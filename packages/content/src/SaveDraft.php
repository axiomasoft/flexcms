<?php

declare(strict_types=1);

namespace FlexCMS\Content;

use CoreX\Context\Contracts\CurrentWorkScope;
use CoreX\Context\Contracts\DataScopeFactory;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Contracts\WorkScopeRunner;
use FlexCMS\Content\Documents\CollectReferences;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Documents\ValidateDocument;
use FlexCMS\Content\Documents\ValidatedDocument;
use FlexCMS\Content\Editing\BlockPalette;
use FlexCMS\Content\Editing\DraftPatch;
use FlexCMS\Content\Editing\DraftReceipt;
use FlexCMS\Content\Editing\PageDraftMapper;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Internal\ContentAuthorizer;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;

/**
 * Atomic, idempotent, optimistic-concurrency draft saver owned by CMS Content.
 *
 * Guarantees:
 * - Authorization & scope verified before AND inside transaction after shared role/user locks.
 * - Runs inside CoreX WorkScopeRunner so corex_scope_tickets never leak.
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
        private readonly ValidateDocument $validateDocument,
        private readonly PageDraftMapper $mapper,
        private readonly BlockRegistry $registry,
        private readonly ContentAuthorizer $authorizer = new ContentAuthorizer(),
        private readonly CollectReferences $collectReferences = new CollectReferences(),
    ) {}

    /**
     * @param array<string, array<string, mixed>> $lockedValuesByInstance
     * @param array<string, array<string, mixed>> $sharedSections
     * @param array<string, array<string, mixed>> $themeDefaultsByBlock
     */
    public function handle(
        SiteScope $scope,
        Viewer $viewer,
        DraftPatch $patch,
        ?DraftDocument $initialDocument = null,
        array $lockedValuesByInstance = [],
        array $sharedSections = [],
        array $themeDefaultsByBlock = [],
    ): DraftReceipt {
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
        ): DraftReceipt {
            // 2. Verify active CoreX work scope and take canonical shared locks on site/user/roles.
            $principal = $this->authorizer->assertAllowed($scope, $viewer, 'write', $patch->nodeId);
            $authorId = $principal->principalId();

            if (app()->bound(DataScopeFactory::class) && app()->bound(CurrentWorkScope::class)) {
                $data = app(DataScopeFactory::class)->forCurrentPrincipal(app(TenantContextResolver::class)->current());
                app(CurrentWorkScope::class)->assert($data, DB::connection());
            }

            $keyCols = $scope->key()->columns();
            DB::table('sit_sites')->where($keyCols)->sharedLock()->first();
            DB::table('sit_users')->where($keyCols)->where('subject_id', $authorId)->sharedLock()->first();

            $subject = ['principal_type' => 'user', 'principal_id' => $authorId];
            $roles = DB::table('aut_role_assignments')->where($subject)->sharedLock()->pluck('role_id');
            DB::table('aut_role_matrix')->whereIn('role_id', $roles)->where('entity_key', \FlexCMS\Sites\SitesModule::NODE)
                ->sharedLock()->get(['action', 'scope']);
            DB::table('aut_direct_grants')->where($subject)->sharedLock()->get(['permission_key']);

            // 3. Re-verify authorization under locks (blocks concurrent role revocation before commit).
            $this->authorizer->assertAllowed($scope, $viewer, 'write', $patch->nodeId);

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
                if (!$lockedRow['discarded'] && $lockedRow['document'] !== null && $lockedRow['author_id'] === $authorId && hash_equals($lockedRow['input_hash'], $inputHash)) {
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

            $hasActiveDraft = $lockedRow !== null && !$lockedRow['discarded'] && $lockedRow['document'] !== null;
            $existingRowVersion = null;

            // 6. Optimistic concurrency check (expectedVersion) & initialDocument identity verification.
            if (!$hasActiveDraft) {
                if ($patch->expectedVersion !== 0) {
                    throw new ContentException(
                        'stale_draft',
                        409,
                        'Страница изменена в другой вкладке. Сравните с последней версией.',
                        [['field' => $this->conflictField($patch), 'code' => 'version_mismatch']],
                    );
                }
                if ($initialDocument === null) {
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
                $validatedExisting = $this->validateDocument->handle(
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
                ? $this->mapper->applyExternalPatch($baseDoc, $patch, $lockedValuesByInstance, $resolvedSharedSections)
                : $this->mapper->applyPatch($baseDoc, $patch, $lockedValuesByInstance, $resolvedSharedSections);
            $this->assertNewSectionBindingsCompatible($baseDoc, $patched, $resolvedSharedSections);
            $nextDoc = $patched->withBody($patched->body, $nextVersion);
            // UI choices are advisory; verify ID targets again at the write boundary.
            $targets = [];
            if ($nextDoc->body instanceof PageBody && $nextDoc->body->parentId !== $baseDoc->body->parentId
                && $nextDoc->body->parentId !== null) {
                $targets[] = $nextDoc->body->parentId;
            }
            if ($nextDoc->body instanceof \FlexCMS\Content\Documents\MenuBody) {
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
                if ($this->rows->readDraft($scope, $targetKey) === null && $this->rows->latestRevisionNumber($scope, $targetKey) === 0) {
                    throw new ContentException('hidden', 404, 'Navigation target is not available in this language.');
                }
            }

            $validated = $this->validateDocument->handle(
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
                    $readSections = (new \FlexCMS\Content\Editing\SharedSections($this->rows, $this->authorizer))->require(
                        $scope, $viewer, $docKey->locale, $nextDoc->body->values['preset'],
                        forWrite: true, activeDrafts: false,
                    );
                }
                $this->validateDocument->handle(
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

        // Aggregate commands (CreatePage) already own a transaction and its admission.
        // CurrentWorkScope::assert inside $write verifies/pins that caller's admission;
        // keep the savepoint so a caller that catches a failure cannot retain a partial draft.
        if (DB::transactionLevel() > 0 && app()->bound('sites.data')) {
            return DB::transaction(function () use ($write): DraftReceipt {
                app(CurrentWorkScope::class)->assert(app('sites.data'), DB::connection());
                return $write();
            });
        }

        return DB::transaction(fn (): DraftReceipt => app()->bound('sites.data')
            ? app(WorkScopeRunner::class)->run(app('sites.data'), $write)
            : $write());
    }

    /**
     * Atomically soft-discards an unconfirmed draft under the same authorization & row locks as SaveDraft::handle().
     * Requires expectedVersion so a stale tab (e.g. d1) cannot discard a newer draft (e.g. d2),
     * and advances version monotonically so recreating a draft cannot reuse prior version numbers.
     */
    public function discardDraft(
        SiteScope $scope,
        Viewer $viewer,
        DocumentKey $key,
        int $expectedVersion,
        ?string $operationKey = null,
    ): int {
        if ($key->scope != $scope) {
            throw new ContentException('site_mismatch', 404, 'DocumentKey scope does not match SiteScope.');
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

            if (app()->bound(DataScopeFactory::class) && app()->bound(CurrentWorkScope::class)) {
                $data = app(DataScopeFactory::class)->forCurrentPrincipal(app(TenantContextResolver::class)->current());
                app(CurrentWorkScope::class)->assert($data, DB::connection());
            }

            $keyCols = $scope->key()->columns();
            DB::table('sit_sites')->where($keyCols)->sharedLock()->first();
            DB::table('sit_users')->where($keyCols)->where('subject_id', $authorId)->sharedLock()->first();

            $subject = ['principal_type' => 'user', 'principal_id' => $authorId];
            $roles = DB::table('aut_role_assignments')->where($subject)->sharedLock()->pluck('role_id');
            DB::table('aut_role_matrix')->whereIn('role_id', $roles)->where('entity_key', \FlexCMS\Sites\SitesModule::NODE)
                ->sharedLock()->get(['action', 'scope']);
            DB::table('aut_direct_grants')->where($subject)->sharedLock()->get(['permission_key']);

            $this->authorizer->assertAllowed($scope, $viewer, 'write', $key->nodeId);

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

        return DB::transaction(fn (): int => app()->bound('sites.data')
            ? app(WorkScopeRunner::class)->run(app('sites.data'), $discard)
            : $discard());
    }

    private function assertInitialDocumentMatchesTarget(
        SiteScope $scope,
        DocumentKey $expectedKey,
        NodeKind $expectedKind,
        DraftDocument $initialDocument,
    ): void {
        if ($initialDocument->key->scope != $scope) {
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

        if (!$baseDoc->body instanceof PageBody) {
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
     * @param array<string, array<string, mixed>> $sharedSections
     * @return array<string, array<string, mixed>>
     */
    private function resolveSharedSectionsForPatch(
        SiteScope $scope,
        Viewer $viewer,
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
        $reader = new \FlexCMS\Content\Editing\SharedSections($this->rows, $this->authorizer);
        foreach ([...$optional, ...$required] as $id) {
            if (!is_string($id) || $id === '') {
                throw new ContentException('invalid_preset', 422, 'Section reference must be a non-empty string.');
            }
            // W1 server documents can reference a local section node before its body exists.
            // Preserve that explicit context port, but never accept a foreign/missing node.
            // Every new selection must resolve a real same-site section document.
            if (!in_array($id, $required, true)) {
                $node = $this->rows->findNode($scope, $id);
                if ($node === null || $node['kind'] !== NodeKind::Section) {
                    throw new ContentException('unknown_section', 422, 'Section is unavailable in this site.');
                }
                $key = new DocumentKey($scope, $id, $baseDoc->key->locale);
                if ($this->rows->latestRevisionNumber($scope, $key) === 0 && $this->rows->readDraft($scope, $key) === null) {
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
        if (!$next->body instanceof PageBody) { return; }
        $existing = $base->body instanceof PageBody ? $this->indexPlacements($base->body->slots) : [];
        $palette = new BlockPalette($this->registry);
        foreach ($this->indexPlacements($next->body->slots) as $id => $placement) {
            if ($placement->preset === null || (isset($existing[$id]) && $existing[$id]->preset === $placement->preset)) { continue; }
            // A copy retains its source's existing binding; it is not a new selection.
            $sourceId = $placement->origin['copiedFrom'] ?? null;
            if (is_string($sourceId) && isset($existing[$sourceId])
                && $existing[$sourceId]->type === $placement->type
                && $existing[$sourceId]->preset === $placement->preset) { continue; }
            $schema = $this->validateDocument->blockSchema($placement->type);
            $values = $sections[$placement->preset]['values'] ?? [];
            if (!$palette->compatible($schema, $values)) {
                throw new ContentException('incompatible_section', 422, 'Section is incompatible with this block.');
            }
        }
    }

    /**
     * @param array<string, Slot> $slots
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
