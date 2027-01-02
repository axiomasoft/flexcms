<?php

declare(strict_types=1);

namespace Flex\Publication;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\Revision;
use Flex\Content\Documents\RevisionKey;
use Flex\Foundation\Audit\Contracts\AuditLogger;
use Flex\Foundation\Audit\Data\AuditEntry;
use Flex\Foundation\Audit\Enums\ActorType;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Media\Publication\ConfirmPlacements;
use Flex\Media\Publication\PreparedPlacement;
use Flex\Outbox\Contracts\EventPublisherInterface;
use Flex\Publication\Contracts\CatalogRouteAdapter;
use Flex\Publication\Contracts\PublishReleaseObserver;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Contracts\SnapshotVerifier;
use Flex\Publication\Data\ApprovalConsumption;
use Flex\Publication\Data\BeforeAfter;
use Flex\Publication\Data\ExpectedHead;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\PublishInput;
use Flex\Publication\Data\ReleaseCandidate;
use Flex\Publication\Data\ReleaseReceipt;
use Flex\Publication\Events\PublicationReleased;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Publication\Internal\CandidateStore;
use Flex\Publication\Internal\CanonicalJson;
use Flex\Publication\Internal\PublicationAuthorizer;
use Flex\Publication\Internal\SnapshotNormalizer;
use Flex\Publication\Routes\CompileRoutes;
use Flex\Workflow\Approvals\ApprovalBatchException;
use Flex\Workflow\Approvals\ApprovalBatchRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * Sole writer of `pub_releases`, `pub_routes`, and `pub_release_heads`.
 * The head switch, audit and outbox write commit together.
 */
class PublishRelease
{
    public function __construct(
        private readonly ReleaseRepository $releases,
        private readonly PublicationAuthorizer $authorizer,
        private readonly ?DocumentRepository $documentRows = null,
        private readonly ?CompareImpact $compareImpact = null,
        private readonly ?CandidateStore $candidates = null,
        private readonly ?EventPublisherInterface $eventPublisher = null,
        private readonly ?ConfirmPlacements $placements = null,
        private readonly ?SnapshotVerifier $snapshotVerifier = null,
        private readonly ?PrepareRelease $preparer = null,
        private readonly ?AuditLogger $auditLogger = null,
        private readonly ?PublishReleaseObserver $observer = null,
        private readonly ?ApprovalBatchRepository $approvals = null,
        private readonly ?CatalogRouteAdapter $catalogRoutes = null,
        private readonly ?ReservedSubtreeRegistry $reservedSubtrees = null,
    ) {}

    public function handle(
        ExecutionContext $scope,
        Principal $viewer,
        PublishInput $input,
    ): ReleaseReceipt {
        $requiredRight = $input->purpose === 'extension_fallback' ? 'extensions_disable' : 'publish';
        $this->authorizer->assertAllowed($scope, $viewer, $requiredRight);

        $revisions = $input->normalizedRevisions();
        $inputHash = PrepareRelease::computeInputHash(
            scope: $scope,
            purpose: $input->purpose,
            baseReleaseNo: $input->baseReleaseNo,
            revisions: $revisions,
            impactRef: $input->impactRef,
            manifestRef: $input->manifestRef,
        );

        $connection = $this->releases->db();

        return $connection->transaction(function () use ($scope, $viewer, $input, $revisions, $inputHash, $requiredRight, $connection): ReleaseReceipt {
            $head = $this->releases->lockHead($scope);
            $auth = $this->authorizer->lockAndVerify($scope, $viewer, $requiredRight);
            $subjectId = $auth['principal']->principalId();

            // A committed operation survives candidate eviction and subsequent head changes.
            $prior = $this->releases->findReceiptByOperationKey($scope, $input->operationKey);
            if ($prior !== null) {
                $receipt = $this->replayReceipt($prior, $subjectId, $inputHash, $revisions);
                $previous = $prior['manifest'];
                if (is_array($previous) && ($previous['placements'] ?? $previous['grants'] ?? []) !== []) {
                    $this->authorizer->assertMediaAllowed($viewer);
                }

                return $receipt;
            }

            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $candidate = $this->preparedCandidate($scope, $subjectId, $input, $now);
            if ($candidate->impactRef !== $input->impactRef || ! hash_equals($candidate->inputHash, $inputHash)) {
                throw new PublicationException('candidate_input_mismatch', 409, 'Publish input does not match prepared candidate.');
            }
            if (! hash_equals($candidate->permissionVersion, $auth['permissionVersion'])) {
                throw new PublicationException('permissions_changed', 403, 'Permissions changed since preparation; re-prepare.');
            }
            if ($head->releaseNo !== $candidate->baseReleaseNo) {
                throw new PublicationException(
                    'head_changed',
                    409,
                    sprintf('Active head changed from %s to %s.', $candidate->baseReleaseNo ?? 'null', $head->releaseNo ?? 'null'),
                    ['expectedBase' => $candidate->baseReleaseNo, 'actualHead' => $head->releaseNo],
                );
            }

            $manifest = $candidate->manifest;
            $this->verifyPinnedRelease($scope, $candidate);
            $active = $head->releaseNo !== null ? $this->releases->load($scope, $head) : null;
            if ($input->purpose === 'extension_fallback'
                && ($candidate->fallbackPackage === null || $manifest->documents !== $active?->documents)) {
                throw new PublicationException('invalid_fallback_diff', 403, 'Extension fallback cannot alter document revisions.');
            }

            if ($input->approval instanceof ApprovalConsumption && $manifest->placements !== []) {
                $published = array_fill_keys(array_map(CanonicalJson::hash(...), $active->placements ?? []), true);
                foreach ($manifest->placements as $entry) {
                    if (! isset($published[CanonicalJson::hash($entry)])) {
                        throw new PublicationException('unapproved_media', 409, 'Approval does not pin a new image placement.');
                    }
                }
            }
            $approvalExpiresAt = $input->approval instanceof ApprovalConsumption
                ? $this->consumeApproval($scope, $input->approval, $candidate)
                : null;
            if ($manifest->placements !== []) {
                $this->confirmPlacements($scope, $manifest, $connection);
            }
            // Both the approval and media locks can wait. Recheck rights after acquiring them.
            if ($approvalExpiresAt instanceof DateTimeImmutable || $manifest->placements !== []) {
                $this->authorizer->assertAllowed($scope, $viewer, $requiredRight);
                if ($manifest->placements !== []) {
                    $this->authorizer->assertMediaAllowed($viewer);
                }
                $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                if ($candidate->expiresAt <= $now) {
                    throw new PublicationException('candidate_expired', 409, 'Prepared candidate expired; prepare again.');
                }
            }

            $this->reverifyDocumentsAndImpact($scope, $viewer, $candidate, $active, $input, $connection);
            if ($input->manifestRef !== ReleaseCandidate::manifestRef($manifest, $candidate->impact, $input->purpose)) {
                throw new PublicationException('candidate_input_mismatch', 409, 'Cached manifest does not match prepared candidate.');
            }
            $this->reverifyExternalSources($scope, $viewer, $candidate);

            if ($approvalExpiresAt instanceof DateTimeImmutable && $approvalExpiresAt <= new DateTimeImmutable) {
                throw new PublicationException('approval_batch_expired', 410, 'Approval expired before commit.');
            }

            $receipt = new ReleaseReceipt(
                operationKey: $input->operationKey,
                releaseNo: $manifest->releaseNo,
                baseReleaseNo: $head->releaseNo,
                revisions: $revisions,
                manifestHash: $manifest->manifestHash,
                impactHash: $candidate->impact->impactHash,
                eventId: (string) Str::uuid7(),
            );
            $this->releases->insertRelease(
                scope: $scope,
                manifest: $manifest,
                operationKey: $receipt->operationKey,
                inputHash: $inputHash,
                subjectId: $subjectId,
                impactHash: $receipt->impactHash,
                eventId: $receipt->eventId,
                createdAt: $now,
            );
            $this->releases->insertRoutes($scope, $receipt->releaseNo, $candidate->routeMap);
            $this->observer?->afterRoutes($receipt->releaseNo);

            $connection->statement('SET CONSTRAINTS ALL IMMEDIATE');

            $this->observer?->beforeHeadAdvance($receipt->releaseNo);
            if (! $this->releases->advance($scope, new ExpectedHead($head->releaseNo), $manifest)) {
                throw new PublicationException('head_cas_failed', 409, 'Failed to advance pub_release_heads via CAS.');
            }
            $this->observer?->afterHeadAdvance($receipt->releaseNo);

            $this->auditLogger?->record($this->auditEntry($candidate, $input->purpose, $receipt, $now));
            if ($this->eventPublisher instanceof EventPublisherInterface) {
                $event = new PublicationReleased(
                    installationId: $scope->installationId,
                    siteId: $scope->scope->scopeId,
                    previousReleaseNo: $receipt->baseReleaseNo,
                    releaseNo: $receipt->releaseNo,
                    manifestHash: $receipt->manifestHash,
                );
                $this->eventPublisher->publish($connection, $event->toEventEnvelope(
                    scope: $scope,
                    eventId: $receipt->eventId,
                    correlationId: $receipt->operationKey,
                    occurredAt: $now,
                ));
            }
            $this->observer?->afterOutbox($receipt->releaseNo);

            return $receipt;
        });
    }

    /**
     * @param  array<string, mixed>  $prior
     * @param  array<string, array<string, int>>  $revisions
     */
    private function replayReceipt(array $prior, string $subjectId, string $inputHash, array $revisions): ReleaseReceipt
    {
        if ($prior['subject_id'] !== $subjectId) {
            throw new PublicationException('receipt_owner_mismatch', 403, 'Receipt belongs to a different principal.');
        }
        if (! hash_equals((string) $prior['input_hash'], $inputHash)) {
            throw new PublicationException('idempotency_conflict', 409, 'Operation key already used with different publication input.');
        }

        return new ReleaseReceipt(
            operationKey: (string) $prior['operation_key'],
            releaseNo: (int) $prior['release_no'],
            baseReleaseNo: $prior['base_release_no'] !== null ? (int) $prior['base_release_no'] : null,
            revisions: $revisions,
            manifestHash: (string) $prior['manifest_hash'],
            impactHash: (string) $prior['impact_hash'],
            eventId: (string) $prior['event_id'],
            replayed: true,
        );
    }

    private function preparedCandidate(ExecutionContext $scope, string $subjectId, PublishInput $input, DateTimeImmutable $now): ReleaseCandidate
    {
        if (! $this->candidates instanceof CandidateStore) {
            throw new PublicationException('candidate_store_unavailable', 503, 'CandidateStore is not configured.');
        }

        $candidate = $this->candidates->getScoped($scope, $subjectId, $input->sessionId, $input->manifestRef);
        if (! $candidate instanceof ReleaseCandidate) {
            $this->throwMissingCandidateReason($scope, $subjectId, $input, $now);
        }

        if ($candidate->expiresAt <= $now) {
            $this->candidates->forgetScoped($scope, $subjectId, $input->sessionId, $candidate->candidateId);
            throw new PublicationException('candidate_expired', 409, 'Prepared candidate expired; prepare again.');
        }
        if (! $candidate->scope->equals($scope)) {
            throw new PublicationException('hidden', 404, 'Candidate belongs to a different site scope.');
        }
        if ($candidate->ownerId !== $subjectId) {
            throw new PublicationException('candidate_owner_mismatch', 403, 'Candidate belongs to a different principal.');
        }
        if ($candidate->sessionId !== $input->sessionId) {
            throw new PublicationException('candidate_session_mismatch', 409, 'Candidate session mismatch; prepare again.');
        }

        return $candidate;
    }

    private function throwMissingCandidateReason(
        ExecutionContext $scope,
        string $ownerId,
        PublishInput $input,
        DateTimeImmutable $now,
    ): never {
        $entries = $this->candidates?->inspectMetadata($input->manifestRef) ?? [];
        if ($entries === []) {
            throw new PublicationException('candidate_missing', 409, 'Prepared candidate not found.');
        }
        $sameSite = array_filter(
            $entries,
            static fn (array $e): bool => $e['installationId'] === $scope->installationId && $e['siteId'] === $scope->scope->scopeId,
        );
        if ($sameSite === []) {
            throw new PublicationException('hidden', 404, 'Candidate belongs to a different site scope.');
        }
        $sameOwner = array_filter($sameSite, static fn (array $e): bool => $e['ownerId'] === $ownerId);
        if ($sameOwner === []) {
            throw new PublicationException('candidate_owner_mismatch', 403, 'Candidate belongs to a different principal.');
        }
        $sameSession = array_find($sameOwner, static fn (array $e): bool => $e['sessionId'] === $input->sessionId);
        if ($sameSession === null) {
            throw new PublicationException('candidate_session_mismatch', 409, 'Candidate session mismatch.');
        }
        $exp = new DateTimeImmutable($sameSession['expiresAt'], new DateTimeZone('UTC'));
        if ($exp <= $now) {
            throw new PublicationException('candidate_expired', 409, 'Prepared candidate expired.');
        }
        throw new PublicationException('candidate_missing', 409, 'Prepared candidate not found.');
    }

    private function verifyPinnedRelease(ExecutionContext $scope, ReleaseCandidate $candidate): void
    {
        if (! $this->preparer instanceof PrepareRelease) {
            return;
        }

        $releaseInfo = $this->preparer->verifyReleaseAndTheme($scope, $candidate->release, $candidate->theme);
        $expectedChecksum = $candidate->manifest->assets['registryChecksum'] ?? null;
        if (is_string($expectedChecksum) && $expectedChecksum !== '' && ! hash_equals($expectedChecksum, $releaseInfo['registryChecksum'])) {
            throw new PublicationException('release_changed', 409, "Pinned release '{$candidate->release}' checksum changed before commit.");
        }
    }

    private function reverifyDocumentsAndImpact(
        ExecutionContext $scope,
        Principal $viewer,
        ReleaseCandidate $candidate,
        ?Manifest $activeManifest,
        PublishInput $input,
        ConnectionInterface $connection,
    ): void {
        if (! $this->documentRows instanceof DocumentRepository || ! $this->compareImpact instanceof CompareImpact) {
            $this->verifyReferenceIndexFromJson($connection, $scope, $candidate);

            return;
        }

        $beforeRevs = self::loadRevisions($this->documentRows, $scope, $activeManifest->documents ?? []);
        $afterRevs = self::loadRevisions($this->documentRows, $scope, $candidate->manifest->documents, $beforeRevs);

        foreach ($candidate->revisionHashes as $nodeId => $locales) {
            foreach ($locales as $locale => $expectedHash) {
                $actual = $afterRevs[$nodeId][$locale] ?? null;
                if ($actual === null || ! hash_equals($expectedHash, $actual->documentHash)) {
                    throw new PublicationException('revision_changed', 409, "Revision {$nodeId}/{$locale} hash diverged before commit.");
                }
            }
        }

        $comparison = new BeforeAfter(
            baseGeneration: $candidate->baseReleaseNo,
            beforeRevisions: $beforeRevs,
            afterRevisions: $afterRevs,
            lockedValuesByInstance: $candidate->manifest->lockedValues,
            themeDefaultsByBlock: $candidate->manifest->themeDefaults,
            sourceVersions: $candidate->impact->sourceVersions,
            verifyIndex: true,
        );

        if ($input->purpose !== 'extension_fallback') {
            $changes = self::changedRevisions($comparison, $input);
            if ($changes !== []) {
                $this->authorizer->assertDocumentsAllowed($scope, $viewer, $changes);
            }
        }

        $impact = $this->compareImpact->handle($scope, $viewer, $comparison);
        if (! hash_equals($candidate->impact->impactHash, $impact->impactHash)) {
            throw new PublicationException('impact_changed', 409, 'Calculated impact changed between preparation and commit.');
        }

        // A shared section can change an existing page without changing its revision.
        // Only the fresh comparison determines these additional record permissions.
        if ($input->purpose === 'extension_fallback') {
            return;
        }
        $inherited = [];
        foreach ($impact->affectedPages as $page) {
            $nodeId = (string) $page['nodeId'];
            $locale = (string) $page['locale'];
            if ($page['beforeRevision'] === $page['afterRevision'] && ! isset($input->revisions[$nodeId][$locale])) {
                $inherited[] = $afterRevs[$nodeId][$locale];
            }
        }
        if ($inherited !== []) {
            $this->authorizer->assertDocumentsAllowed($scope, $viewer, $inherited);
        }
    }

    /** @return list<Revision> */
    private static function changedRevisions(BeforeAfter $comparison, PublishInput $input): array
    {
        $changed = [];
        foreach ($comparison->beforeRevisions as $nodeId => $locales) {
            foreach (array_diff_key($locales, $comparison->afterRevisions[$nodeId] ?? []) as $withdrawn) {
                $changed[] = $withdrawn;
            }
        }
        foreach ($comparison->afterRevisions as $nodeId => $locales) {
            foreach ($locales as $locale => $revision) {
                $previous = $comparison->beforeRevisions[$nodeId][$locale] ?? null;
                if ($revision->key->revision !== $previous?->key->revision || isset($input->revisions[$nodeId][$locale])) {
                    $changed[] = $revision;
                }
            }
        }

        return $changed;
    }

    /**
     * @param  array<string, array<string, int>>  $docMap
     * @param  array<string, array<string, Revision>>  $baseline
     * @return array<string, array<string, Revision>>
     */
    private static function loadRevisions(DocumentRepository $documents, ExecutionContext $scope, array $docMap, array $baseline = []): array
    {
        $revisions = [];
        foreach ($docMap as $nodeId => $locales) {
            foreach ($locales as $locale => $number) {
                $key = new RevisionKey(new DocumentKey($scope, $nodeId, $locale), $number);
                $previous = $baseline[$nodeId][$locale] ?? null;
                $revisions[$nodeId][$locale] = $previous?->key->equals($key) === true
                    ? $previous
                    : $documents->read($scope, $key);
            }
        }

        return $revisions;
    }

    private function verifyReferenceIndexFromJson(ConnectionInterface $connection, ExecutionContext $scope, ReleaseCandidate $candidate): void
    {
        // PrepareRelease pins source versions even before the shared document index was introduced.
        // A JSON reference check cannot replace record permissions or typed impact verification.
        if (! $this->compareImpact instanceof CompareImpact
            || $candidate->impact->sourceVersions !== []
            || $candidate->manifest->sharedDocumentIds !== null) {
            throw new PublicationException('publication_verification_unavailable', 503, 'Publication requires document and impact verification.');
        }

        $loaded = [];
        foreach ($candidate->manifest->documents as $docId => $locales) {
            foreach ($locales as $locale => $revision) {
                $row = $connection->selectOne(
                    'SELECT document FROM cms_revisions WHERE installation_id = ? AND site_id = ? AND document_id = ? AND locale = ? AND revision = ?',
                    [$scope->installationId, $scope->scope->scopeId, strtolower($docId), $locale, $revision],
                );
                if (! is_object($row) || ! property_exists($row, 'document') || ! is_string($row->document)) {
                    throw new PublicationException('missing_revision', 404, "Revision {$docId}/{$locale}#{$revision} not found.");
                }
                $decoded = json_decode($row->document, true, flags: JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $docMap = [];
                    foreach ($decoded as $k => $v) {
                        $docMap[(string) $k] = $v;
                    }
                    $loaded[$docId][$locale] = [
                        'revision' => $revision,
                        'document' => $docMap,
                    ];
                }
            }
        }

        $impact = $this->compareImpact->analyzeRelease(
            ctx: $scope,
            beforeDocs: [],
            afterDocs: $loaded,
            verifyMultiset: true,
            connection: $connection,
            baseReleaseNo: $candidate->baseReleaseNo,
        );
        if (! hash_equals($candidate->impact->impactHash, $impact->impactHash)) {
            throw new PublicationException('impact_changed', 409, 'Calculated impact changed between preparation and commit.');
        }
    }

    private function reverifyExternalSources(ExecutionContext $scope, Principal $viewer, ReleaseCandidate $candidate): void
    {
        foreach ($candidate->manifest->snapshots as $collection => $snapshot) {
            $verifier = $this->snapshotVerifier ?? throw new PublicationException('snapshot_verifier_unavailable', 503, 'SnapshotVerifier is required.');
            $normalized = SnapshotNormalizer::verifyAndNormalize($scope, $snapshot, $collection);
            $status = $verifier->confirm($scope, $viewer, $collection, $normalized['canonical'])['status'];
            if ($status !== 'unchanged') {
                throw new PublicationException(
                    $status === 'denied' ? 'forbidden' : 'source_changed',
                    $status === 'denied' ? 403 : 409,
                    "External snapshot '{$collection}' changed before commit.",
                );
            }
        }

        if ($candidate->catalogVerifications === []) {
            return;
        }

        $adapter = $candidate->changeSet->catalogAdapter ?? $this->catalogRoutes;
        if (! $adapter instanceof CatalogRouteAdapter) {
            throw new PublicationException('catalog_adapter_unavailable', 503, 'CatalogRouteAdapter is required.');
        }
        CompileRoutes::reverifyCatalogBeforeCommit(
            scope: $scope,
            entries: $candidate->routeMap->entries,
            catalogVerifications: $candidate->catalogVerifications,
            adapter: $adapter,
            reservedSubtrees: $candidate->routeMap->reservedSubtrees,
        );
    }

    private function consumeApproval(ExecutionContext $scope, ApprovalConsumption $approval, ReleaseCandidate $candidate): DateTimeImmutable
    {
        if (! $this->approvals instanceof ApprovalBatchRepository) {
            throw new PublicationException('approval_repository_unavailable', 503, 'ApprovalBatchRepository is required to consume an approval batch.');
        }
        try {
            $batch = $this->approvals->consume(
                batchId: $approval->batchId,
                payloadHash: $approval->payloadHash,
                installationId: $scope->installationId,
                scopeType: $scope->scope->scopeType,
                scopeId: $scope->scope->scopeId,
            );
        } catch (ApprovalBatchException $e) {
            throw new PublicationException($e->errorCode, $e->httpStatus, $e->getMessage(), previous: $e);
        }

        // The caller can supply a valid batch hash for a different candidate. Check the locked
        // approval against the complete release, including revisions inherited from the head.
        $manifest = $candidate->manifest;
        $expected = [
            'action' => 'publication.release',
            'context' => ApprovalConsumption::context($scope),
            'siteId' => $scope->scope->scopeId,
            'currentReleaseNo' => $candidate->baseReleaseNo,
            'candidateRevisions' => $manifest->documents,
            'theme' => $manifest->theme,
            'releaseId' => $manifest->release,
        ];
        $approved = array_intersect_key($batch->items[0] ?? [], $expected);
        $allowed = ApprovalConsumption::changes(
            $scope, $candidate->baseReleaseNo, $manifest->documents, $manifest->theme,
            $manifest->release, $this->reservedSubtrees?->all() ?? [],
        );
        if (count($batch->items) !== 1
            || ($candidate->changeSet->catalogAdapter instanceof CatalogRouteAdapter && $candidate->changeSet->catalogAdapter !== $this->catalogRoutes)
            || $candidate->changeSet->toCacheArray() !== $allowed->toCacheArray()
            || CanonicalJson::encode($approved) !== CanonicalJson::encode($expected)) {
            throw new PublicationException('approval_batch_payload_mismatch', 409, 'Approval does not match the candidate release.');
        }

        return $batch->expiresAt;
    }

    private function confirmPlacements(ExecutionContext $scope, Manifest $manifest, ConnectionInterface $transaction): void
    {
        $selection = [];
        try {
            foreach ($manifest->placements as $entry) {
                if (! is_array($entry)) {
                    throw new \InvalidArgumentException('A placement ID alone does not identify a verified image.');
                }
                $selection[] = PreparedPlacement::fromManifest($entry);
            }
            if (! $this->placements instanceof ConfirmPlacements) {
                throw new PublicationException('media_unavailable', 503, 'Media confirmation is required.');
            }
            $this->placements->handle($scope, $selection, $transaction);
        } catch (\InvalidArgumentException|\RuntimeException $error) {
            if ($error instanceof \RuntimeException && ! in_array($error->getCode(), [404, 409, 410], true)) {
                throw $error;
            }
            throw new PublicationException('grant_changed', 409, 'A prepared image is no longer available.', previous: $error);
        }
    }

    private function auditEntry(ReleaseCandidate $candidate, string $purpose, ReleaseReceipt $receipt, DateTimeImmutable $now): AuditEntry
    {
        $scope = $candidate->scope;

        return new AuditEntry(
            action: 'publication.'.$purpose,
            actorType: ActorType::User,
            actorId: $candidate->ownerId,
            entityType: 'cms.site',
            entityId: $scope->scope->scopeId,
            changes: JsonDocuments::capture([
                'previousReleaseNo' => $receipt->baseReleaseNo,
                'releaseNo' => $receipt->releaseNo,
                'revisions' => $receipt->revisions,
                'fallbackPackage' => $candidate->fallbackPackage,
            ]),
            context: JsonDocuments::capture([
                'installationId' => $scope->installationId,
                'siteId' => $scope->scope->scopeId,
                'operationKey' => $receipt->operationKey,
                'manifestHash' => $receipt->manifestHash,
                'impactHash' => $receipt->impactHash,
                'eventId' => $receipt->eventId,
            ]),
            occurredAt: $now,
            workspaceId: null,
        );
    }
}
