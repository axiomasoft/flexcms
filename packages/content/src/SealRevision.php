<?php

declare(strict_types=1);

namespace Flex\Content;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Flex\Access\Contracts\AccessChecker;
use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\NodeKind;
use Flex\Content\Documents\ReferenceSet;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Documents\ValidateDocument;
use Flex\Content\Editing\RevisionRequest;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Internal\ContentAuthorizer;
use Flex\Content\Internal\DocumentRows;
use Flex\Content\Internal\RawRevisionPersistence;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Render\Exceptions\BlockReleaseUnavailableException;
use Illuminate\Database\ConnectionInterface;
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
        private readonly ContentAuthorizer $authorizer,
        private readonly AccessChecker $accessChecker,
        private readonly ?ValidateDocument $validateDocument = null,
        private readonly CollectReferences $collectReferences = new CollectReferences,
        private readonly ?ConnectionInterface $connection = null,
    ) {}

    public static function forConnection(
        ConnectionInterface $connection,
        AccessChecker $accessChecker,
        CollectReferences $collectReferences = new CollectReferences,
    ): self {
        return new self(
            rows: new DocumentRows($connection),
            authorizer: new ContentAuthorizer($accessChecker),
            accessChecker: $accessChecker,
            collectReferences: $collectReferences,
            connection: $connection,
        );
    }

    /**
     * Raw-JSON revision sealer: atomically seals a draft into `cms_revisions` +
     * `cms_references` with monotonic revision numbering and exact multiset verification.
     *
     * @param  ?Closure(ReferenceSet): ReferenceSet  $referenceMutator  Optional fault-injection hook for testing multiset guard rollback
     * @return array{documentId: string, locale: string, revision: int, documentHash: string, referenceCount: int}
     */
    public function sealDocument(
        ExecutionContext $ctx,
        RevisionRequest $request,
        Principal $principal,
        ?Closure $referenceMutator = null,
    ): array {
        return (new RawRevisionPersistence($this->connection ?? DB::connection(), $this->accessChecker, $this->collectReferences))
            ->seal($ctx, $request, $principal, $referenceMutator);
    }

    public function readReferences(
        ExecutionContext $ctx,
        string $documentId,
        string $locale,
        int $revision,
        ?string $sourceKey = null,
    ): ReferenceSet {
        return (new RawRevisionPersistence($this->connection ?? DB::connection(), $this->accessChecker, $this->collectReferences))
            ->readReferences($ctx, $documentId, $locale, $revision, $sourceKey);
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
        return (new RawRevisionPersistence($this->connection ?? DB::connection(), $this->accessChecker, $this->collectReferences))
            ->incomingReferences($ctx, $kind, $target, $revisionMap);
    }

    /**
     * @param  array<string, array<string, mixed>>  $sharedSections
     * @param  array<string, array<string, mixed>>  $lockedValuesByInstance
     * @param  array<string, array<string, mixed>>  $themeDefaultsByBlock
     */
    public function handle(
        ExecutionContext $scope,
        Principal $viewer,
        SealRequest $request,
        array $sharedSections = [],
        array $lockedValuesByInstance = [],
        array $themeDefaultsByBlock = [],
    ): RevisionKey {
        if (! $this->validateDocument instanceof ValidateDocument) {
            throw BlockReleaseUnavailableException::missing();
        }
        $validateDocument = $this->validateDocument;

        $this->authorizer->assertAllowed($scope, $viewer, 'seal', $request->nodeId);

        $write = function () use (
            $scope,
            $viewer,
            $request,
            $sharedSections,
            $lockedValuesByInstance,
            $themeDefaultsByBlock,
            $validateDocument,
        ): RevisionKey {
            $principal = $this->authorizer->assertAllowed($scope, $viewer, 'seal', $request->nodeId);
            $authorId = $principal->principalId();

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

            $validated = $validateDocument->handle(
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

            $this->rows->append($scope, $revision, $refs);

            return $revisionKey;
        };

        return DB::transaction($write);
    }
}
