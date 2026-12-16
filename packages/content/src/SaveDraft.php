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
use FlexCMS\Content\Documents\ValidateDocument;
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
            }

            $docKey = new DocumentKey($scope, $patch->nodeId, $patch->locale);
            $lockedDraft = $this->rows->lockDraft($scope, $docKey);
            $inputHash = $patch->canonicalInputHash();

            // 5. Exact replay check BEFORE version comparison!
            if ($lockedDraft !== null && $lockedDraft['operation_key'] === $patch->operationKey) {
                if ($lockedDraft['author_id'] === $authorId && hash_equals($lockedDraft['input_hash'], $inputHash)) {
                    $validatedExisting = $this->validateDocument->handle(
                        $scope,
                        $viewer,
                        $lockedDraft['document'],
                        $sharedSections,
                        $lockedValuesByInstance,
                        $themeDefaultsByBlock,
                    );
                    $refs = $this->collectReferences->handle($scope, $validatedExisting);

                    return new DraftReceipt(
                        nodeId: $patch->nodeId,
                        locale: $patch->locale,
                        version: $lockedDraft['version'],
                        baseRevision: $lockedDraft['base_revision'],
                        operationKey: $lockedDraft['operation_key'],
                        inputHash: $lockedDraft['input_hash'],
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

            // 6. Verify schemaRef matches release or known block schemaRef.
            $this->assertKnownSchemaRef($patch->schemaRef);

            // 7. Optimistic concurrency check (expectedVersion).
            if ($lockedDraft === null) {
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
                $baseDoc = $initialDocument;
            } else {
                if ($lockedDraft['version'] !== $patch->expectedVersion) {
                    throw new ContentException(
                        'stale_draft',
                        409,
                        'Страница изменена в другой вкладке. Сравните с последней версией.',
                        [['field' => $this->conflictField($patch), 'code' => 'version_mismatch']],
                    );
                }
                $baseDoc = $lockedDraft['document'];
            }

            // 8. Apply operations onto server's locked document by ID (never blind replace) and validate.
            $nextVersion = $patch->expectedVersion + 1;
            $patched = $this->mapper->applyPatch($baseDoc, $patch, $lockedValuesByInstance);
            $nextDoc = $patched->withBody($patched->body, $nextVersion);

            $validated = $this->validateDocument->handle(
                $scope,
                $viewer,
                $nextDoc,
                $sharedSections,
                $lockedValuesByInstance,
                $themeDefaultsByBlock,
            );
            $refs = $this->collectReferences->handle($scope, $validated);

            $provisionalReceipt = new DraftReceipt(
                nodeId: $patch->nodeId,
                locale: $patch->locale,
                version: $nextVersion,
                baseRevision: $nextDoc->baseRevision,
                operationKey: $patch->operationKey,
                inputHash: $inputHash,
                documentHash: $validated->canonicalHash,
                replayed: false,
                references: $refs,
            );

            $savedVersion = $this->rows->save($scope, $nextDoc, $provisionalReceipt, $authorId, $patch->expectedVersion);

            return new DraftReceipt(
                nodeId: $patch->nodeId,
                locale: $patch->locale,
                version: $savedVersion,
                baseRevision: $nextDoc->baseRevision,
                operationKey: $patch->operationKey,
                inputHash: $inputHash,
                documentHash: $validated->canonicalHash,
                replayed: false,
                references: $refs,
            );
        };

        return DB::transaction(fn (): DraftReceipt => app()->bound('sites.data')
            ? app(WorkScopeRunner::class)->run(app('sites.data'), $write)
            : $write());
    }

    private function assertKnownSchemaRef(string $schemaRef): void
    {
        if ($schemaRef === $this->registry->releaseId || $schemaRef === $this->registry->baseRelease) {
            return;
        }
        foreach ($this->registry->blocks as $spec) {
            if ($spec->schemaRef === $schemaRef || $spec->key === $schemaRef) {
                return;
            }
        }

        throw new ContentException(
            'unknown_schema',
            422,
            "Unknown schemaRef '{$schemaRef}'.",
            [['field' => 'schemaRef', 'code' => 'unknown_schema']],
        );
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
