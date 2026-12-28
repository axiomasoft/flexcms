<?php

declare(strict_types=1);

namespace FlexCMS\Content;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Content\Documents\CollectReferences;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\ReferenceSet;
use FlexCMS\Content\Documents\Revision;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\ValidateDocument;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Content\Internal\ContentAuthorizer;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Sites\Access\SiteAccessGuard;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;

/**
 * Seals a validated draft (or restores a fresh copy from a previous revision) into an immutable
 * cms_revisions row + derived cms_references rows in ONE atomic PostgreSQL transaction.
 * Never mutates pub_heads or previously sealed revisions.
 */
final class SealRevision
{
    public function __construct(
        private readonly DocumentRows $rows,
        private readonly ValidateDocument $validateDocument,
        private readonly CollectReferences $collectReferences = new CollectReferences,
        private readonly ContentAuthorizer $authorizer = new ContentAuthorizer,
    ) {}

    /**
     * @param  array<string, array<string, mixed>>  $sharedSections
     * @param  array<string, array<string, mixed>>  $lockedValuesByInstance
     * @param  array<string, array<string, mixed>>  $themeDefaultsByBlock
     * @param  ?Closure(): void  $beforeReferencesHook  Optional hook for rollback fault-injection tests
     */
    public function handle(
        SiteScope $scope,
        Viewer $viewer,
        SealRequest $request,
        array $sharedSections = [],
        array $lockedValuesByInstance = [],
        array $themeDefaultsByBlock = [],
        ?Closure $beforeReferencesHook = null,
    ): RevisionKey {
        $this->authorizer->assertAllowed($scope, $viewer, 'seal', $request->nodeId);

        $write = function () use (
            $scope,
            $viewer,
            $request,
            $sharedSections,
            $lockedValuesByInstance,
            $themeDefaultsByBlock,
            $beforeReferencesHook,
        ): RevisionKey {
            $principal = $this->authorizer->assertAllowed($scope, $viewer, 'seal', $request->nodeId);
            $authorId = $principal->principalId();
            $guard = app(SiteAccessGuard::class);
            $guard->assertCurrentWorkScope(DB::connection());
            $guard->lockForWrite($scope, $authorId);

            $this->authorizer->assertAllowed($scope, $viewer, 'seal', $request->nodeId);

            $node = $this->rows->lockNode($scope, $request->nodeId);
            if ($node === null) {
                throw new ContentException('hidden', 404, "Node '{$request->nodeId}' not found.");
            }
            if ($node['kind'] === NodeKind::Section) {
                $this->authorizer->assertAllowed($scope, $viewer, 'section_write', $request->nodeId);
            }

            $docKey = new DocumentKey($scope, $request->nodeId, $request->locale);

            if ($request->restoreFromRevision !== null) {
                $previous = $this->rows->read($scope, new RevisionKey($docKey, $request->restoreFromRevision));
                $candidateDoc = $previous->toDraftDocument(0);
                $source = $request->source !== 'draft'
                    ? $request->source
                    : 'restore:'.$previous->key->label($previous->kind);
            } else {
                $lockedDraft = $this->rows->lockDraft($scope, $docKey);
                if ($lockedDraft === null) {
                    throw new ContentException('hidden', 404, "Draft not found for '{$request->nodeId}'.");
                }
                if ($lockedDraft['version'] !== $request->expectedDraftVersion) {
                    throw new ContentException(
                        'stale_draft',
                        409,
                        'Draft version changed before sealing revision.',
                        [['field' => $request->nodeId, 'code' => 'version_mismatch']],
                    );
                }
                $candidateDoc = $lockedDraft['document'];
                $source = $request->source === 'draft' ? 'draft:d'.$lockedDraft['version'] : $request->source;
            }

            $validated = $this->validateDocument->handle(
                $scope,
                $viewer,
                $candidateDoc,
                $sharedSections,
                $lockedValuesByInstance,
                $themeDefaultsByBlock,
            );

            $nextRevisionNum = $this->rows->latestRevisionNumber($scope, $docKey) + 1;
            $revisionKey = new RevisionKey($docKey, $nextRevisionNum);
            $refs = $this->collectReferences->handle($scope, $validated, $revisionKey);

            $revision = new Revision(
                key: $revisionKey,
                format: $candidateDoc->format,
                schemaVersion: $candidateDoc->schemaVersion,
                kind: $node['kind'],
                body: $candidateDoc->body,
                authorId: $authorId,
                source: $source,
                documentHash: $candidateDoc->canonicalHash($revisionKey->label($node['kind'])),
                createdAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
            );

            if ($beforeReferencesHook instanceof Closure) {
                // Insert revision first then trigger hook so rollback atomicity is genuinely testable!
                $this->rows->append($scope, $revision, new ReferenceSet);
                $beforeReferencesHook();
                $this->rows->rebuildReferences($scope, $revisionKey, $refs);
            } else {
                $this->rows->append($scope, $revision, $refs);
            }

            return $revisionKey;
        };

        return app(SiteAccessGuard::class)->runInWriteTransaction($write, DB::connection());
    }
}
