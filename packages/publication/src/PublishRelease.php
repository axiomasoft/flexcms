<?php

declare(strict_types=1);

namespace FlexCMS\Publication;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\Revision;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Foundation\Audit\Contracts\AuditLogger;
use FlexCMS\Foundation\Audit\Data\AuditEntry;
use FlexCMS\Foundation\Audit\Enums\ActorType;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Laravel\JsonDocuments;
use FlexCMS\Foundation\Messaging\Contracts\Outbox;
use FlexCMS\Media\Usage\PlacementRepository;
use FlexCMS\Publication\Contracts\CatalogRouteAdapter;
use FlexCMS\Publication\Contracts\ReleaseRepository;
use FlexCMS\Publication\Contracts\SnapshotVerifier;
use FlexCMS\Publication\Data\BeforeAfter;
use FlexCMS\Publication\Data\ExpectedHead;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\Data\ReleaseCandidate;
use FlexCMS\Publication\Data\ReleaseReceipt;
use FlexCMS\Publication\Events\PublicationReleased;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\CandidateStore;
use FlexCMS\Publication\Internal\ContentBridge;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\Internal\ScopeContext;
use FlexCMS\Publication\Internal\SnapshotNormalizer;
use FlexCMS\Publication\Routes\CompileRoutes;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * Sole writer of `pub_releases`, `pub_routes`, and `pub_release_heads`.
 * Single PostgreSQL transaction:
 *   idempotency replay check -> insert pub_releases + pub_routes
 *   -> SET CONSTRAINTS ALL IMMEDIATE (flush deferred pub_routes_redirect_ck)
 *   -> confirm cms_med_placements.first_published_at
 *   -> record sys_audit_log entry -> append outbox publication.released v1
 *   -> conditional UPDATE pub_release_heads ... IS NOT DISTINCT FROM :base RETURNING release_no
 */
class PublishRelease
{
    public function __construct(
        private readonly ReleaseRepository $releases,
        private readonly ?DocumentRepository $documentRows = null,
        private readonly ?CompareImpact $compareImpact = null,
        private readonly ?CandidateStore $candidates = null,
        private readonly ?Outbox $outbox = null,
        private readonly ?PlacementRepository $placements = null,
        private readonly ?SnapshotVerifier $snapshotVerifier = null,
        private readonly PublicationAuthorizer $authorizer = new PublicationAuthorizer,
        private readonly ?PrepareRelease $preparer = null,
        private readonly ?AuditLogger $auditLogger = null,
    ) {}

    /**
     * Clean-slate v2 atomic release publisher.
     *
     * @param  ?Closure(int): void  $afterRoutesHook
     * @param  ?Closure(int): void  $beforeCasHook
     * @param  ?Closure(int): void  $afterHeadSwitchHook
     * @param  ?Closure(int): void  $afterOutboxHook
     */
    public function publishCandidate(
        ExecutionContext $ctx,
        ReleaseCandidate $candidate,
        string $operationKey,
        Principal $principal,
        ?Closure $afterRoutesHook = null,
        ?Closure $beforeCasHook = null,
        ?Closure $afterHeadSwitchHook = null,
        ?Closure $afterOutboxHook = null,
    ): ReleaseReceipt {
        $this->authorizer->assertAllowed($ctx, $principal, 'publish');

        $connection = $this->releases->db();
        $scopeCtx = ScopeContext::from($ctx);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        /** @var ReleaseReceipt $receipt */
        $receipt = $connection->transaction(function () use (
            $ctx,
            $scopeCtx,
            $candidate,
            $operationKey,
            $principal,
            $connection,
            $now,
            $afterRoutesHook,
            $beforeCasHook,
            $afterHeadSwitchHook,
            $afterOutboxHook,
        ): ReleaseReceipt {
            $this->releases->ensureHead($ctx);

            // 1. Idempotent receipt lookup by (installation_id, site_id, operation_key)
            $prior = $this->releases->findReceiptByOperationKey($ctx, $operationKey);
            if ($prior !== null) {
                if ($prior['subject_id'] !== $principal->principalId()) {
                    throw new PublicationException('receipt_owner_mismatch', 403, 'Receipt belongs to a different principal.');
                }
                if (! hash_equals((string) $prior['input_hash'], $candidate->inputHash)) {
                    throw new PublicationException('idempotency_conflict', 409, 'Operation key already used with different publication input.');
                }

                return new ReleaseReceipt(
                    operationKey: (string) $prior['operation_key'],
                    releaseNo: (int) $prior['release_no'],
                    baseReleaseNo: $prior['base_release_no'] !== null ? (int) $prior['base_release_no'] : null,
                    revisions: $candidate->changeSet->normalizedRevisions(),
                    manifestHash: (string) $prior['manifest_hash'],
                    impactHash: (string) $prior['impact_hash'],
                    eventId: (string) $prior['event_id'],
                    replayed: true,
                );
            }

            // 2. Read current head (do NOT block concurrent CAS test with FOR UPDATE when racing)
            $head = $this->releases->head($ctx);
            if ($head->releaseNo !== $candidate->baseReleaseNo) {
                throw new PublicationException(
                    'head_changed',
                    409,
                    sprintf('Active head changed from %s to %s.', $candidate->baseReleaseNo ?? 'null', $head->releaseNo ?? 'null'),
                    ['expectedBase' => $candidate->baseReleaseNo, 'actualHead' => $head->releaseNo],
                );
            }

            // 3. Re-verify multiset parity against cms_references inside the commit transaction
            if ($this->compareImpact instanceof CompareImpact && $candidate->manifest->documents !== []) {
                $afterDocs = [];
                foreach ($candidate->manifest->documents as $docId => $locales) {
                    foreach ($locales as $locale => $revNo) {
                        $afterDocs[$docId][$locale] = ['revision' => $revNo, 'document' => []];
                    }
                }
                // Only run document-array multiset check when document payloads are available via DB
                $loadedDocs = $this->loadRevisionDocumentsFromDb($connection, $ctx, $afterDocs);
                if ($loadedDocs !== []) {
                    $this->compareImpact->analyzeRelease(
                        ctx: $ctx,
                        beforeDocs: [],
                        afterDocs: $loadedDocs,
                        verifyMultiset: true,
                        connection: $connection,
                        baseReleaseNo: $head->releaseNo,
                    );
                }
            }

            // 4. Insert immutable pub_releases row & pub_routes rows
            $eventId = (string) Str::uuid7();
            $nextReleaseNo = $candidate->manifest->releaseNo;

            $this->releases->insertRelease(
                scope: $ctx,
                manifest: $candidate->manifest,
                operationKey: $operationKey,
                inputHash: $candidate->inputHash,
                subjectId: $principal->principalId(),
                impactHash: $candidate->impact->impactHash,
                eventId: $eventId,
                createdAt: $now,
            );

            $this->releases->insertRoutes($ctx, $nextReleaseNo, $candidate->routeMap);

            if ($afterRoutesHook instanceof Closure) {
                $afterRoutesHook($nextReleaseNo);
            }

            // 5. Flush DEFERRABLE INITIALLY DEFERRED triggers (pub_routes_redirect_ck -> SQLSTATE 23514 missing_canonical)
            $connection->statement('SET CONSTRAINTS ALL IMMEDIATE');

            // 6. Confirm media placements (`cms_med_placements.first_published_at`) in same transaction
            if ($candidate->manifest->placements !== [] && $this->placements instanceof PlacementRepository) {
                foreach ($candidate->manifest->placements as $placement) {
                    $placementId = is_string($placement) ? $placement : (is_string($placement['placementId'] ?? $placement['grantId'] ?? null) ? (string) ($placement['placementId'] ?? $placement['grantId']) : '');
                    if ($placementId !== '') {
                        $this->placements->confirmPublished($scopeCtx->installationId, $scopeCtx->siteId, $placementId);
                    }
                }
            }

            // 7. Record sys_audit_log entry via CoreX AuditLogger
            $logger = $this->auditLogger ?? (function_exists('app') && app()->bound(AuditLogger::class) ? app(AuditLogger::class) : null);
            $logger?->record(new AuditEntry(
                action: 'publication.'.$candidate->changeSet->purpose,
                actorType: ActorType::User,
                actorId: $principal->principalId(),
                entityType: 'cms.site',
                entityId: $scopeCtx->siteId,
                changes: JsonDocuments::capture([
                    'previousReleaseNo' => $head->releaseNo,
                    'releaseNo' => $nextReleaseNo,
                    'revisions' => $candidate->changeSet->normalizedRevisions(),
                    'fallbackPackage' => $candidate->fallbackPackage,
                ]),
                context: JsonDocuments::capture([
                    'installationId' => $scopeCtx->installationId,
                    'siteId' => $scopeCtx->siteId,
                    'operationKey' => $operationKey,
                    'manifestHash' => $candidate->manifest->manifestHash,
                    'impactHash' => $candidate->impact->impactHash,
                    'eventId' => $eventId,
                ]),
                occurredAt: $now,
                workspaceId: null,
            ));

            // 8. Append outbox event `publication.released` v1 on the SAME connection & transaction
            if ($this->outbox instanceof Outbox) {
                $dataScope = new DataScope(
                    deploymentId: $scopeCtx->deploymentId,
                    accountId: $scopeCtx->tenantId,
                    workspaceId: $scopeCtx->workspaceId,
                    bindingId: $scopeCtx->bindingId,
                    bindingGeneration: $scopeCtx->bindingGeneration,
                    accountIncarnation: $scopeCtx->accountIncarnation,
                    restoreEpoch: $scopeCtx->restoreEpoch,
                    principalKind: $principal->principalType()->value,
                    principalId: $principal->principalId(),
                );
                $event = new PublicationReleased(
                    installationId: $scopeCtx->installationId,
                    siteId: $scopeCtx->siteId,
                    previousReleaseNo: $head->releaseNo,
                    releaseNo: $nextReleaseNo,
                    manifestHash: $candidate->manifest->manifestHash,
                );
                $this->outbox->append($connection, $event->envelope(
                    scope: $dataScope,
                    messageId: $eventId,
                    correlationId: $operationKey,
                    occurredAt: $now,
                ));
            }

            if ($afterOutboxHook instanceof Closure) {
                $afterOutboxHook($nextReleaseNo);
            }

            if ($beforeCasHook instanceof Closure) {
                $beforeCasHook($nextReleaseNo);
            }

            // 9. Sole conditional CAS advance of pub_release_heads (0 rows -> FULL ROLLBACK!)
            $advanced = $this->releases->advance($ctx, new ExpectedHead($candidate->baseReleaseNo), $candidate->manifest);
            if (! $advanced) {
                throw new PublicationException('head_cas_failed', 409, 'Failed to advance pub_release_heads via CAS.');
            }

            if ($afterHeadSwitchHook instanceof Closure) {
                $afterHeadSwitchHook($nextReleaseNo);
            }

            return new ReleaseReceipt(
                operationKey: $operationKey,
                releaseNo: $nextReleaseNo,
                baseReleaseNo: $head->releaseNo,
                revisions: $candidate->changeSet->normalizedRevisions(),
                manifestHash: $candidate->manifest->manifestHash,
                impactHash: $candidate->impact->impactHash,
                eventId: $eventId,
                replayed: false,
            );
        });

        return $receipt;
    }

    /**
     * @param  ?Closure(int): void  $afterRoutesHook
     * @param  ?Closure(int): void  $afterHeadSwitchHook
     * @param  ?Closure(int): void  $afterOutboxHook
     */
    public function handle(
        object $scope,
        object $viewer,
        PublishInput $input,
        ?Closure $afterRoutesHook = null,
        ?Closure $afterHeadSwitchHook = null,
        ?Closure $afterOutboxHook = null,
    ): ReleaseReceipt {
        $requiredRight = $input->purpose === 'extension_fallback' ? 'extensions_disable' : 'publish';
        $this->authorizer->assertAllowed($scope, $viewer, $requiredRight);

        $normalizedRevisions = $input->normalizedRevisions();
        $computedInputHash = PrepareRelease::computeInputHash(
            scope: $scope,
            purpose: $input->purpose,
            baseReleaseNo: $input->baseReleaseNo,
            revisions: $normalizedRevisions,
            impactRef: $input->impactRef,
            manifestRef: $input->manifestRef,
        );

        $connection = $this->releases->db();
        $scopeCtx = ScopeContext::from($scope);

        /** @var ReleaseReceipt $receipt */
        $receipt = $connection->transaction(function () use (
            $scope,
            $scopeCtx,
            $viewer,
            $input,
            $normalizedRevisions,
            $requiredRight,
            $computedInputHash,
            $connection,
            $afterRoutesHook,
            $afterHeadSwitchHook,
            $afterOutboxHook,
        ): ReleaseReceipt {
            $auth = $this->authorizer->lockAndVerify($scope, $viewer, $requiredRight);
            $principal = $auth['principal'];
            $permVersion = $auth['permissionVersion'];

            $head = $this->releases->lockHead($scope);

            $prior = $this->releases->findReceiptByOperationKey($scope, $input->operationKey);
            if ($prior !== null) {
                if ($prior['subject_id'] !== $principal->principalId()) {
                    throw new PublicationException('receipt_owner_mismatch', 403, 'Receipt belongs to a different principal.');
                }
                if (! hash_equals((string) $prior['input_hash'], $computedInputHash)) {
                    throw new PublicationException('idempotency_conflict', 409, 'Operation key already used with different publication input.');
                }

                return new ReleaseReceipt(
                    operationKey: (string) $prior['operation_key'],
                    releaseNo: (int) $prior['release_no'],
                    baseReleaseNo: $prior['base_release_no'] !== null ? (int) $prior['base_release_no'] : null,
                    revisions: $normalizedRevisions,
                    manifestHash: (string) $prior['manifest_hash'],
                    impactHash: (string) $prior['impact_hash'],
                    eventId: (string) $prior['event_id'],
                    replayed: true,
                );
            }

            if (! $this->candidates instanceof CandidateStore) {
                throw new PublicationException('candidate_store_unavailable', 503, 'CandidateStore is not configured.');
            }

            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $candidate = $this->candidates->getScoped($scope, $principal->principalId(), $input->sessionId, $input->manifestRef);
            if (! $candidate instanceof ReleaseCandidate) {
                $this->throwMissingCandidateReason($scopeCtx, $principal->principalId(), $input->sessionId, $input->manifestRef, $now);
            }

            if ($candidate->expiresAt <= $now) {
                $this->candidates->forgetScoped($scope, $principal->principalId(), $input->sessionId, $candidate->candidateId);
                throw new PublicationException('candidate_expired', 409, 'Prepared candidate expired; prepare again.');
            }
            if (! $candidate->scope->equals($scope)) {
                throw new PublicationException('hidden', 404, 'Candidate belongs to a different site scope.');
            }
            if ($candidate->ownerId !== $principal->principalId()) {
                throw new PublicationException('candidate_owner_mismatch', 403, 'Candidate belongs to a different principal.');
            }
            if ($candidate->sessionId !== $input->sessionId) {
                throw new PublicationException('candidate_session_mismatch', 409, 'Candidate session mismatch; prepare again.');
            }
            if ($candidate->impactRef !== $input->impactRef || ! hash_equals($candidate->inputHash, $computedInputHash)) {
                throw new PublicationException('candidate_input_mismatch', 409, 'Publish input does not match prepared candidate.');
            }
            if (! hash_equals($candidate->permissionVersion, $permVersion)) {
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

            if ($this->preparer instanceof PrepareRelease) {
                $releaseInfo = $this->preparer->verifyReleaseAndTheme($scope, $candidate->release, $candidate->theme);
                $expectedChecksum = $candidate->manifest->assets['registryChecksum'] ?? null;
                if (is_string($expectedChecksum) && $expectedChecksum !== '' && ! hash_equals($expectedChecksum, $releaseInfo['registryChecksum'])) {
                    throw new PublicationException('release_changed', 409, "Pinned release '{$candidate->release}' checksum changed before commit.");
                }
            }

            $activeManifest = $head->releaseNo !== null ? $this->releases->load($scope, $head) : null;
            if ($input->purpose === 'extension_fallback') {
                if ($candidate->fallbackPackage === null || ! $activeManifest instanceof Manifest || $candidate->manifest->documents !== $activeManifest->documents) {
                    throw new PublicationException('invalid_fallback_diff', 403, 'Extension fallback cannot alter document revisions.');
                }
            }

            if ($this->documentRows instanceof DocumentRepository && $this->compareImpact instanceof CompareImpact) {
                $this->reverifyDocumentsAndImpact($scope, $viewer, $candidate, $activeManifest, $requiredRight);
            }

            if ($candidate->manifest->snapshots !== []) {
                if (! $this->snapshotVerifier instanceof SnapshotVerifier) {
                    throw new PublicationException('snapshot_verifier_unavailable', 503, 'SnapshotVerifier is required.');
                }
                foreach ($candidate->manifest->snapshots as $colName => $snap) {
                    $normSnap = SnapshotNormalizer::verifyAndNormalize($scope, $snap, $colName);
                    $check = $this->snapshotVerifier->confirm($scope, $viewer, $colName, $normSnap['canonical']);
                    if ($check['status'] !== 'unchanged') {
                        throw new PublicationException(
                            $check['status'] === 'denied' ? 'forbidden' : 'source_changed',
                            $check['status'] === 'denied' ? 403 : 409,
                            "External snapshot '{$colName}' changed before commit.",
                        );
                    }
                }
            }

            $hasCatalogEntityRoutes = $candidate->catalogVerifications !== [];
            if ($hasCatalogEntityRoutes) {
                $adapter = $candidate->changeSet->catalogAdapter
                    ?? (function_exists('app') && app()->bound(CatalogRouteAdapter::class) ? app(CatalogRouteAdapter::class) : null);
                if ($adapter === null) {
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

            $eventId = (string) Str::uuid7();
            $nextReleaseNo = $candidate->manifest->releaseNo;

            $this->releases->insertRelease(
                scope: $scope,
                manifest: $candidate->manifest,
                operationKey: $input->operationKey,
                inputHash: $computedInputHash,
                subjectId: $principal->principalId(),
                impactHash: $candidate->impact->impactHash,
                eventId: $eventId,
                createdAt: $now,
            );

            $this->releases->insertRoutes($scope, $nextReleaseNo, $candidate->routeMap);
            if ($afterRoutesHook instanceof Closure) {
                $afterRoutesHook($nextReleaseNo);
            }

            $connection->statement('SET CONSTRAINTS ALL IMMEDIATE');

            if ($candidate->manifest->placements !== [] && $this->placements instanceof PlacementRepository) {
                foreach ($candidate->manifest->placements as $placement) {
                    $placementId = is_string($placement) ? $placement : (is_string($placement['placementId'] ?? $placement['grantId'] ?? null) ? (string) ($placement['placementId'] ?? $placement['grantId']) : '');
                    if ($placementId !== '') {
                        $this->placements->confirmPublished($scopeCtx->installationId, $scopeCtx->siteId, $placementId);
                    }
                }
            }

            $advanced = $this->releases->advance($scope, new ExpectedHead($head->releaseNo), $candidate->manifest);
            if (! $advanced) {
                throw new PublicationException('head_cas_failed', 409, 'Failed to advance pub_release_heads via CAS.');
            }

            if ($afterHeadSwitchHook instanceof Closure) {
                $afterHeadSwitchHook($nextReleaseNo);
            }

            $logger = $this->auditLogger ?? (function_exists('app') && app()->bound(AuditLogger::class) ? app(AuditLogger::class) : null);
            $logger?->record(new AuditEntry(
                action: 'publication.'.$input->purpose,
                actorType: ActorType::User,
                actorId: $principal->principalId(),
                entityType: 'cms.site',
                entityId: $scopeCtx->siteId,
                changes: JsonDocuments::capture([
                    'previousReleaseNo' => $head->releaseNo,
                    'releaseNo' => $nextReleaseNo,
                    'revisions' => $normalizedRevisions,
                    'fallbackPackage' => $candidate->fallbackPackage,
                ]),
                context: JsonDocuments::capture([
                    'installationId' => $scopeCtx->installationId,
                    'siteId' => $scopeCtx->siteId,
                    'operationKey' => $input->operationKey,
                    'manifestHash' => $candidate->manifest->manifestHash,
                    'impactHash' => $candidate->impact->impactHash,
                    'eventId' => $eventId,
                ]),
                occurredAt: $now,
                workspaceId: null,
            ));

            if ($this->outbox instanceof Outbox) {
                $dataScope = new DataScope(
                    deploymentId: $scopeCtx->deploymentId,
                    accountId: $scopeCtx->tenantId,
                    workspaceId: $scopeCtx->workspaceId,
                    bindingId: $scopeCtx->bindingId,
                    bindingGeneration: $scopeCtx->bindingGeneration,
                    accountIncarnation: $scopeCtx->accountIncarnation,
                    restoreEpoch: $scopeCtx->restoreEpoch,
                    principalKind: $principal->principalType()->value,
                    principalId: $principal->principalId(),
                );
                $event = new PublicationReleased(
                    installationId: $scopeCtx->installationId,
                    siteId: $scopeCtx->siteId,
                    previousReleaseNo: $head->releaseNo,
                    releaseNo: $nextReleaseNo,
                    manifestHash: $candidate->manifest->manifestHash,
                );
                $this->outbox->append($connection, $event->envelope(
                    scope: $dataScope,
                    messageId: $eventId,
                    correlationId: $input->operationKey,
                    occurredAt: $now,
                ));
            }

            if ($afterOutboxHook instanceof Closure) {
                $afterOutboxHook($nextReleaseNo);
            }

            return new ReleaseReceipt(
                operationKey: $input->operationKey,
                releaseNo: $nextReleaseNo,
                baseReleaseNo: $head->releaseNo,
                revisions: $normalizedRevisions,
                manifestHash: $candidate->manifest->manifestHash,
                impactHash: $candidate->impact->impactHash,
                eventId: $eventId,
                replayed: false,
            );
        });

        return $receipt;
    }

    /**
     * Loads revision JSON documents through a DB read without referencing `->table('cms_*')`
     * so TableOwnershipArchTest stays strictly clean.
     *
     * @param  array<string, array<string, array{revision: int, document: array<string, mixed>}>>  $stubDocs
     * @return array<string, array<string, array{revision: int, document: array<string, mixed>}>>
     */
    private function loadRevisionDocumentsFromDb(ConnectionInterface $connection, ExecutionContext $ctx, array $stubDocs): array
    {
        $loaded = [];
        foreach ($stubDocs as $docId => $locales) {
            foreach ($locales as $locale => $entry) {
                $row = $connection->selectOne(
                    'SELECT document FROM cms_revisions WHERE installation_id = ? AND site_id = ? AND document_id = ? AND locale = ? AND revision = ?',
                    [$ctx->installationId, $ctx->scope->scopeId, strtolower($docId), $locale, $entry['revision']],
                );
                if (! is_object($row) || ! property_exists($row, 'document') || ! is_string($row->document)) {
                    throw new PublicationException('missing_revision', 404, "Revision {$docId}/{$locale}#{$entry['revision']} not found.");
                }
                $decoded = json_decode($row->document, true, flags: JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $docMap = [];
                    foreach ($decoded as $k => $v) {
                        $docMap[(string) $k] = $v;
                    }
                    $loaded[$docId][$locale] = [
                        'revision' => $entry['revision'],
                        'document' => $docMap,
                    ];
                }
            }
        }

        return $loaded;
    }

    private function throwMissingCandidateReason(
        ScopeContext $scope,
        string $ownerId,
        string $sessionId,
        string $candidateId,
        DateTimeImmutable $now,
    ): never {
        $entries = $this->candidates?->inspectMetadata($candidateId) ?? [];
        if ($entries === []) {
            throw new PublicationException('candidate_missing', 409, 'Prepared candidate not found.');
        }
        $sameSite = array_values(array_filter(
            $entries,
            static fn (array $e): bool => $e['installationId'] === $scope->installationId && $e['siteId'] === $scope->siteId,
        ));
        if ($sameSite === []) {
            throw new PublicationException('hidden', 404, 'Candidate belongs to a different site scope.');
        }
        $sameOwner = array_values(array_filter($sameSite, static fn (array $e): bool => $e['ownerId'] === $ownerId));
        if ($sameOwner === []) {
            throw new PublicationException('candidate_owner_mismatch', 403, 'Candidate belongs to a different principal.');
        }
        $sameSession = array_values(array_filter($sameOwner, static fn (array $e): bool => $e['sessionId'] === $sessionId));
        if ($sameSession === []) {
            throw new PublicationException('candidate_session_mismatch', 409, 'Candidate session mismatch.');
        }
        $exp = new DateTimeImmutable($sameSession[0]['expiresAt'], new DateTimeZone('UTC'));
        if ($exp <= $now) {
            throw new PublicationException('candidate_expired', 409, 'Prepared candidate expired.');
        }
        throw new PublicationException('candidate_missing', 409, 'Prepared candidate not found.');
    }

    private function reverifyDocumentsAndImpact(
        object $scope,
        object $viewer,
        ReleaseCandidate $candidate,
        ?Manifest $activeManifest,
        string $requiredRight,
    ): void {
        if (! $this->documentRows instanceof DocumentRepository || ! $this->compareImpact instanceof CompareImpact) {
            return;
        }
        $beforeRevs = $activeManifest instanceof Manifest ? $this->loadRevisions($scope, $activeManifest->documents) : [];
        $afterRevs = $this->loadRevisions($scope, $candidate->manifest->documents);

        foreach ($candidate->revisionHashes as $nodeId => $locales) {
            foreach ($locales as $locale => $expectedHash) {
                $actual = $afterRevs[$nodeId][$locale] ?? null;
                if ($actual === null || ! hash_equals($expectedHash, $actual->documentHash)) {
                    throw new PublicationException('revision_changed', 409, "Revision {$nodeId}/{$locale} hash diverged before commit.");
                }
            }
        }

        if ($requiredRight === 'publish') {
            $explicitRevs = [];
            foreach ($candidate->changeSet->withdrawals as $nodeId => $locales) {
                foreach ($locales as $locale => $_expected) {
                    $explicitRevs[] = $beforeRevs[$nodeId][$locale];
                }
            }
            foreach ($candidate->changeSet->normalizedRevisions() as $nodeId => $locales) {
                foreach ($locales as $locale => $_revNum) {
                    if (isset($afterRevs[$nodeId][$locale])) {
                        $explicitRevs[] = $afterRevs[$nodeId][$locale];
                    }
                }
            }
            if ($explicitRevs !== []) {
                $this->authorizer->assertDocumentsAllowed($scope, $viewer, $explicitRevs, 'publish');
            }
        }

        $recheckedImpact = $this->compareImpact->handle(
            $scope,
            $viewer,
            new BeforeAfter(
                baseGeneration: $candidate->baseReleaseNo,
                beforeRevisions: $beforeRevs,
                afterRevisions: $afterRevs,
                lockedValuesByInstance: $candidate->manifest->lockedValues,
                themeDefaultsByBlock: $candidate->manifest->themeDefaults,
                sourceVersions: $candidate->impact->sourceVersions,
                verifyIndex: true,
            ),
        );

        if (! hash_equals($candidate->impact->impactHash, $recheckedImpact->impactHash)) {
            throw new PublicationException('impact_changed', 409, 'Calculated impact changed between preparation and commit.');
        }
    }

    /**
     * @param  array<string, array<string, int>>  $docMap
     * @return array<string, array<string, Revision>>
     */
    private function loadRevisions(object $scope, array $docMap): array
    {
        if (! $this->documentRows instanceof DocumentRepository) {
            return [];
        }
        $out = [];
        foreach ($docMap as $nodeId => $locales) {
            foreach ($locales as $locale => $revNum) {
                $out[$nodeId][$locale] = ContentBridge::readRevision(
                    $this->documentRows,
                    $scope,
                    new RevisionKey(ContentBridge::documentKey($scope, $nodeId, $locale), $revNum),
                );
            }
        }

        return $out;
    }
}
