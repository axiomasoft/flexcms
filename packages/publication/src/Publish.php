<?php

declare(strict_types=1);

namespace FlexCMS\Publication;

use Closure;
use CoreX\Audit\Contracts\AuditLogger;
use CoreX\Audit\Data\AuditEntry;
use CoreX\Audit\Enums\ActorType;
use CoreX\Context\Contracts\CurrentWorkScope;
use CoreX\Context\Contracts\DataScopeFactory;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Contracts\WorkScopeRunner;
use CoreX\Data\Laravel\JsonDocuments;
use CoreX\Messaging\Contracts\Outbox;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\Revision;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\MediaPublication\ConfirmGrantUses;
use FlexCMS\MediaPublication\Contracts\MediaGrantRepository;
use FlexCMS\MediaPublication\Contracts\RestrictionJournal;
use FlexCMS\MediaPublication\GrantRef;
use FlexCMS\Publication\Contracts\CatalogRouteAdapter;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Contracts\SnapshotVerifier;
use FlexCMS\Publication\Data\BeforeAfter;
use FlexCMS\Publication\Data\ExpectedHead;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Data\PublicationCandidate;
use FlexCMS\Publication\Data\PublicationReceipt;
use FlexCMS\Publication\Data\PublishInput;
use FlexCMS\Publication\Events\PublicationChanged;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Internal\CandidateStore;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\Internal\SnapshotNormalizer;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Sites\Context\SiteDataContext;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Str;

/**
 * Sole writer of pub_generations, pub_routes, and pub_heads (C4 / T11).
 * Executes atomically in ONE PostgreSQL transaction on the application connection inside WorkScopeRunner:
 * lock auth + head -> idempotent receipt check -> scoped candidate lookup -> re-verify permissions (per-doc),
 * release/theme, impact (N09), snapshots, catalog adapter, media grants (T10/C10, fail-closed)
 * -> insert generation + routes -> confirm media grants -> CAS head -> audit -> CoreX Outbox::append -> commit.
 */
final class Publish
{
    public function __construct(
        private readonly GenerationRepository $generations,
        private readonly DocumentRepository $documentRows,
        private readonly CompareImpact $compareImpact,
        private readonly CandidateStore $candidates,
        private readonly Outbox $outbox,
        private readonly ?ConfirmGrantUses $confirmGrantUses = null,
        private readonly ?SnapshotVerifier $snapshotVerifier = null,
        private readonly PublicationAuthorizer $authorizer = new PublicationAuthorizer,
        private readonly ?PreparePublication $preparer = null,
        private readonly ?AuditLogger $auditLogger = null,
    ) {}

    /**
     * @param  ?Closure(int): void  $afterRoutesHook  Optional fault-injection hook after route inserts
     * @param  ?Closure(int): void  $afterHeadSwitchHook  Optional fault-injection hook after CAS head switch (before outbox/commit)
     * @param  ?Closure(int): void  $afterOutboxHook  Optional fault-injection hook after Outbox::append (before commit)
     */
    public function handle(
        SiteScope $scope,
        Viewer $viewer,
        PublishInput $input,
        ?Closure $afterRoutesHook = null,
        ?Closure $afterHeadSwitchHook = null,
        ?Closure $afterOutboxHook = null,
    ): PublicationReceipt {
        $requiredRight = $input->purpose === 'extension_fallback' ? 'extensions_disable' : 'publish';
        $this->authorizer->assertAllowed($scope, $viewer, $requiredRight);

        $normalizedRevisions = $input->normalizedRevisions();
        $computedInputHash = PreparePublication::computeInputHash(
            scope: $scope,
            purpose: $input->purpose,
            baseGeneration: $input->baseGeneration,
            revisions: $normalizedRevisions,
            impactRef: $input->impactRef,
            manifestRef: $input->manifestRef,
        );

        $work = function () use (
            $scope,
            $viewer,
            $input,
            $normalizedRevisions,
            $requiredRight,
            $computedInputHash,
            $afterRoutesHook,
            $afterHeadSwitchHook,
            $afterOutboxHook,
        ): PublicationReceipt {
            $connection = $this->generations->db();

            // 1. Lock site/auth rows & re-verify permission inside transaction.
            $auth = $this->authorizer->lockAndVerify($scope, $viewer, $requiredRight);
            $principal = $auth['principal'];
            $permVersion = $auth['permissionVersion'];

            // Verify DataScope on the exact physical connection (CoreX C2).
            $dataScope = app(DataScopeFactory::class)->forCurrentPrincipal(app(TenantContextResolver::class)->current());
            app(CurrentWorkScope::class)->assert($dataScope, $connection);

            // 2. Lock pub_heads row FOR UPDATE to serialize publication commands per site.
            $head = $this->generations->lockHead($scope);

            // 3. Idempotent receipt lookup BEFORE checking candidate/head (04-publication.md line 60!).
            $prior = $this->generations->findReceiptByOperationKey($scope, $input->operationKey);
            if ($prior !== null) {
                if ($prior['subject_id'] !== $principal->principalId()) {
                    throw new PublicationException(
                        'receipt_owner_mismatch',
                        403,
                        'Receipt belongs to a different principal.',
                    );
                }
                if (! hash_equals($prior['input_hash'], $computedInputHash)) {
                    throw new PublicationException(
                        'idempotency_conflict',
                        409,
                        'Operation key already used with different publication input.',
                        ['operationKey' => $input->operationKey],
                    );
                }

                // T11-R1-14: Always return the exact original normalized revisions (even when []).
                return new PublicationReceipt(
                    operationKey: $prior['operation_key'],
                    generation: (int) $prior['generation'],
                    baseGeneration: $prior['base_generation'],
                    revisions: $normalizedRevisions,
                    manifestHash: $prior['manifest_hash'],
                    impactHash: $prior['impact_hash'],
                    eventId: $prior['event_id'],
                    replayed: true,
                );
            }

            // 4. Resolve and validate server-side PublicationCandidate by composite (scope, principal, session, candidateId) (T11-R1-06).
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $candidate = $this->candidates->getScoped($scope, $principal->principalId(), $input->sessionId, $input->manifestRef);
            if (! $candidate instanceof PublicationCandidate) {
                $this->throwMissingCandidateReason($scope, $principal->principalId(), $input->sessionId, $input->manifestRef, $now);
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

            // 5. Verify active head still matches candidate base generation.
            if ($head->generation !== $candidate->baseGeneration) {
                throw new PublicationException(
                    'head_changed',
                    409,
                    sprintf(
                        'Active head changed from %s to %s; recalculate impact and re-prepare.',
                        $candidate->baseGeneration ?? 'null',
                        $head->generation ?? 'null',
                    ),
                    ['expectedBase' => $candidate->baseGeneration, 'actualHead' => $head->generation],
                );
            }

            // 6. Re-verify pinned release & theme integrity inside transaction (T11-R1-08).
            if ($this->preparer instanceof PreparePublication) {
                $releaseInfo = $this->preparer->verifyReleaseAndTheme($scope, $candidate->release, $candidate->theme);
                $expectedChecksum = $candidate->manifest->assets['registryChecksum'] ?? null;
                if (is_string($expectedChecksum) && $expectedChecksum !== '' && ! hash_equals($expectedChecksum, $releaseInfo['registryChecksum'])) {
                    throw new PublicationException(
                        'release_changed',
                        409,
                        "Pinned release '{$candidate->release}' checksum changed before commit.",
                    );
                }
            }

            // 7. Re-verify documents, per-document authorization (T11-R1-03), & CompareImpact (N09) inside transaction.
            $activeManifest = $head->generation !== null ? $this->generations->load($scope, $head) : null;
            if ($input->purpose === 'extension_fallback') {
                if ($candidate->fallbackPackage === null || ! $activeManifest instanceof Manifest || $candidate->manifest->nodes !== $activeManifest->nodes) {
                    throw new PublicationException(
                        'invalid_fallback_diff',
                        403,
                        'Extension fallback cannot alter node revisions or publish drafts.',
                    );
                }
            }
            $this->reverifyDocumentsAndImpact($scope, $viewer, $candidate, $activeManifest, $requiredRight);

            // 8. Re-verify external collection snapshots (T11-R1-07) inside transaction.
            if ($candidate->manifest->snapshots !== []) {
                if (! $this->snapshotVerifier instanceof SnapshotVerifier) {
                    throw new PublicationException(
                        'snapshot_verifier_unavailable',
                        503,
                        'SnapshotVerifier is required to confirm external snapshots before commit.',
                    );
                }
                foreach ($candidate->manifest->snapshots as $colName => $snap) {
                    $normSnap = SnapshotNormalizer::verifyAndNormalize($scope, $snap, $colName);
                    $check = $this->snapshotVerifier->confirm($scope, $viewer, $colName, $normSnap['canonical']);
                    if ($check['status'] !== 'unchanged') {
                        throw new PublicationException(
                            $check['status'] === 'denied' ? 'forbidden' : 'source_changed',
                            $check['status'] === 'denied' ? 403 : 409,
                            "External snapshot '{$colName}' changed before commit ({$check['status']}).",
                            ['collection' => $colName, 'check' => $check],
                        );
                    }
                }
            }

            // 8b. Re-verify store.catalog entity routes against CatalogRouteAdapter before CAS (T11-R1-10).
            $hasCatalogEntityRoutes = $candidate->catalogVerifications !== [];
            if (! $hasCatalogEntityRoutes) {
                foreach ($candidate->routeMap->entries as $entry) {
                    if ($entry->owner === 'store.catalog' && $entry->kind !== 'gone' && Str::isUuid($entry->target)) {
                        $hasCatalogEntityRoutes = true;
                        break;
                    }
                }
            }
            if ($hasCatalogEntityRoutes) {
                $adapter = $candidate->changeSet->catalogAdapter
                    ?? (app()->bound(CatalogRouteAdapter::class) ? app(CatalogRouteAdapter::class) : null);
                if ($adapter === null) {
                    throw new PublicationException(
                        'catalog_adapter_unavailable',
                        503,
                        'CatalogRouteAdapter is required to re-verify catalog routes before commit.',
                    );
                }
                CompileRoutes::reverifyCatalogBeforeCommit(
                    scope: $scope,
                    entries: $candidate->routeMap->entries,
                    catalogVerifications: $candidate->catalogVerifications,
                    adapter: $adapter,
                    reservedSubtrees: $candidate->routeMap->reservedSubtrees,
                );
            }

            // 9. Re-verify ALL manifest media grants (newly selected AND carried-forward) against mga_sources/mga_grants/C10 (T11-R1-01/02)!
            $hasAnyMedia = $candidate->manifest->grants !== [] || $candidate->changeSet->grants !== [];
            if ($hasAnyMedia) {
                if (! app()->bound(RestrictionJournal::class)) {
                    throw new PublicationException(
                        'journal_unavailable',
                        503,
                        'RestrictionJournal is required to verify media grants before commit.',
                    );
                }
                $this->reverifyManifestGrants($scope, $candidate->manifest);
                if ($candidate->changeSet->grants !== []) {
                    $confirmer = $this->confirmGrantUses
                        ?? (class_exists(ConfirmGrantUses::class) ? app()->make(ConfirmGrantUses::class) : null);
                    if ($confirmer === null) {
                        throw new PublicationException(
                            'grant_confirmer_unavailable',
                            503,
                            'ConfirmGrantUses is required to confirm selected media grants.',
                        );
                    }
                    try {
                        $confirmer->handle($scope, $viewer, $candidate->changeSet->grants);
                    } catch (Denied $e) {
                        throw new PublicationException(
                            $e->getMessage(),
                            $e->getCode() !== 0 ? $e->getCode() : 409,
                            "Grant confirmation failed: {$e->getMessage()}.",
                            previous: $e,
                        );
                    }
                }
            }

            // 10. Persist generation & routes atomically on the SAME connection.
            $eventId = (string) Str::uuid7();
            $nextGen = $candidate->manifest->generation;

            $this->generations->insertGeneration(
                scope: $scope,
                manifest: $candidate->manifest,
                operationKey: $input->operationKey,
                inputHash: $computedInputHash,
                subjectId: $principal->principalId(),
                impactHash: $candidate->impact->impactHash,
                eventId: $eventId,
                createdAt: $now,
            );

            $this->generations->insertRoutes($scope, $nextGen, $candidate->routeMap);
            if ($afterRoutesHook instanceof Closure) {
                $afterRoutesHook($nextGen);
            }

            // 11. Conditional CAS update on pub_heads.
            $advanced = $this->generations->advance($scope, new ExpectedHead($head->generation), $candidate->manifest);
            if (! $advanced) {
                throw new PublicationException('head_cas_failed', 409, 'Failed to advance pub_heads via CAS.');
            }

            if ($afterHeadSwitchHook instanceof Closure) {
                $afterHeadSwitchHook($nextGen);
            }

            // 12. Record audit entry through CoreX AuditLogger contract (safe technical fields only; no tickets/private paths).
            $logger = $this->auditLogger ?? (app()->bound(AuditLogger::class) ? app(AuditLogger::class) : null);
            $logger?->record(new AuditEntry(
                action: 'publication.'.$input->purpose,
                actorType: ActorType::User,
                actorId: $principal->principalId(),
                entityType: 'cms.site',
                entityId: $scope->siteId,
                changes: JsonDocuments::capture([
                    'previousGeneration' => $head->generation !== null ? 'g'.$head->generation : 'g0',
                    'generation' => 'g'.$nextGen,
                    'revisions' => $normalizedRevisions,
                    'fallbackPackage' => $candidate->fallbackPackage,
                ]),
                context: JsonDocuments::capture([
                    'installationId' => $scope->installationId,
                    'siteId' => $scope->siteId,
                    'operationKey' => $input->operationKey,
                    'manifestHash' => $candidate->manifest->manifestHash,
                    'impactHash' => $candidate->impact->impactHash,
                    'eventId' => $eventId,
                ]),
                occurredAt: $now,
                workspaceId: null,
            ));

            // 13. Append publication.changed v1 envelope v2 via CoreX Outbox on the SAME connection & transaction!
            $event = new PublicationChanged(
                installationId: $scope->installationId,
                siteId: $scope->siteId,
                previousGeneration: $head->generation !== null ? 'g'.$head->generation : 'g0',
                generation: 'g'.$nextGen,
                manifestHash: $candidate->manifest->manifestHash,
            );
            $envelope = $event->envelope(
                scope: $dataScope,
                messageId: $eventId,
                correlationId: $input->operationKey,
                occurredAt: $now,
            );
            $this->outbox->append($connection, $envelope);

            if ($afterOutboxHook instanceof Closure) {
                $afterOutboxHook($nextGen);
            }

            // Force PostgreSQL to evaluate all DEFERRABLE INITIALLY DEFERRED constraints (including pub_routes_redirect_ck)
            // BEFORE returning from WorkScopeRunner so any violation triggers a clean transaction rollback and settles
            // the CoreX LocalWrite ticket cleanly (zero outstanding corex_scope_tickets).
            $connection->statement('SET CONSTRAINTS ALL IMMEDIATE');

            return new PublicationReceipt(
                operationKey: $input->operationKey,
                generation: $nextGen,
                baseGeneration: $head->generation,
                revisions: $normalizedRevisions,
                manifestHash: $candidate->manifest->manifestHash,
                impactHash: $candidate->impact->impactHash,
                eventId: $eventId,
                replayed: false,
            );
        };

        $connection = $this->generations->db();

        $dataContext = app(SiteDataContext::class);

        return $connection->transaction(static fn (): PublicationReceipt => $dataContext->has()
            ? app(WorkScopeRunner::class)->run(
                $dataContext->current(),
                static fn (): PublicationReceipt => $connection->transaction($work),
            )
            : $work());
    }

    private function throwMissingCandidateReason(
        SiteScope $scope,
        string $ownerId,
        string $sessionId,
        string $candidateId,
        DateTimeImmutable $now,
    ): never {
        $entries = $this->candidates->inspectMetadata($candidateId);
        if ($entries === []) {
            throw new PublicationException(
                'candidate_missing',
                409,
                'Prepared candidate not found or session lost; run PreparePublication again.',
            );
        }

        $sameSite = array_values(array_filter(
            $entries,
            static fn (array $e): bool => $e['installationId'] === $scope->installationId && $e['siteId'] === $scope->siteId,
        ));
        if ($sameSite === []) {
            throw new PublicationException('hidden', 404, 'Candidate belongs to a different site scope.');
        }

        $sameOwner = array_values(array_filter(
            $sameSite,
            static fn (array $e): bool => $e['ownerId'] === $ownerId,
        ));
        if ($sameOwner === []) {
            throw new PublicationException('candidate_owner_mismatch', 403, 'Candidate belongs to a different principal.');
        }

        $sameSession = array_values(array_filter(
            $sameOwner,
            static fn (array $e): bool => $e['sessionId'] === $sessionId,
        ));
        if ($sameSession === []) {
            throw new PublicationException('candidate_session_mismatch', 409, 'Candidate session mismatch; prepare again.');
        }

        $exp = new DateTimeImmutable($sameSession[0]['expiresAt'], new DateTimeZone('UTC'));
        if ($exp <= $now) {
            throw new PublicationException('candidate_expired', 409, 'Prepared candidate expired; prepare again.');
        }

        throw new PublicationException(
            'candidate_missing',
            409,
            'Prepared candidate not found or session lost; run PreparePublication again.',
        );
    }

    private function reverifyDocumentsAndImpact(
        SiteScope $scope,
        Viewer $viewer,
        PublicationCandidate $candidate,
        ?Manifest $activeManifest,
        string $requiredRight,
    ): void {
        $beforeRevs = $activeManifest instanceof Manifest ? $this->loadRevisions($scope, $activeManifest->nodes) : [];
        $afterRevs = $this->loadRevisions($scope, $candidate->manifest->nodes);

        // Ensure every candidate revision's document_hash still matches what was prepared.
        foreach ($candidate->revisionHashes as $nodeId => $locales) {
            foreach ($locales as $locale => $expectedHash) {
                $actual = $afterRevs[$nodeId][$locale] ?? null;
                if ($actual === null || ! hash_equals($expectedHash, $actual->documentHash)) {
                    throw new PublicationException(
                        'revision_changed',
                        409,
                        "Revision {$nodeId}/{$locale} hash diverged before commit.",
                    );
                }
            }
        }

        // Re-verify per-document authorization inside transaction for explicit revisions (T11-R1-03).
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

        // Re-run CompareImpact (including N09 cms_references parity) inside the transaction using pinned effective inputs!
        $recheckedImpact = $this->compareImpact->handle(
            $scope,
            $viewer,
            new BeforeAfter(
                baseGeneration: $candidate->baseGeneration,
                beforeRevisions: $beforeRevs,
                afterRevisions: $afterRevs,
                lockedValuesByInstance: $candidate->manifest->lockedValues,
                themeDefaultsByBlock: $candidate->manifest->themeDefaults,
                sourceVersions: $candidate->impact->sourceVersions,
                verifyIndex: true,
            ),
        );

        if (! hash_equals($candidate->impact->impactHash, $recheckedImpact->impactHash)) {
            throw new PublicationException(
                'impact_changed',
                409,
                'Calculated impact changed between preparation and commit; recalculate.',
                ['preparedImpactHash' => $candidate->impact->impactHash, 'actualImpactHash' => $recheckedImpact->impactHash],
            );
        }

        if ($requiredRight === 'publish') {
            $affectedRevs = [];
            foreach ($recheckedImpact->affectedPages as $ap) {
                $apNode = (string) ($ap['nodeId'] ?? '');
                $apLocale = (string) ($ap['locale'] ?? '');
                if (isset($afterRevs[$apNode][$apLocale])) {
                    $affectedRevs[] = $afterRevs[$apNode][$apLocale];
                }
            }
            if ($affectedRevs !== []) {
                $this->authorizer->assertDocumentsAllowed($scope, $viewer, $affectedRevs, 'publish');
            }
        }
    }

    private function reverifyManifestGrants(SiteScope $scope, Manifest $manifest): void
    {
        if ($manifest->grants === []) {
            return;
        }
        $grantsRepo = app(MediaGrantRepository::class);
        foreach ($manifest->grants as $g) {
            $grantId = (string) ($g['grantId'] ?? '');
            $version = (int) ($g['version'] ?? 1);
            $expectedConsumer = (string) ($g['consumer'] ?? '');
            $expectedLocHash = (string) ($g['locationHash'] ?? '');
            $expectedFileRef = (string) ($g['fileRef'] ?? '');
            $expectedSha = (string) ($g['sha256'] ?? '');
            $expectedLocale = (string) ($g['locale'] ?? $scope->locale);

            if ($grantId === '' || $expectedConsumer === '' || $expectedLocHash === '') {
                throw new PublicationException('grant_use_mismatch', 409, 'Manifest grant entry is missing placement identity.');
            }
            try {
                [$source, $row] = $grantsRepo->pair($scope, new GrantRef($grantId, $version), true);
                $grantsRepo->allowed($scope, $source, $row);
            } catch (Denied $e) {
                throw new PublicationException(
                    $e->getMessage(),
                    $e->getCode() !== 0 ? $e->getCode() : 410,
                    "Manifest grant '{$grantId}' failed re-verification before commit: {$e->getMessage()}.",
                    ['grantId' => $grantId],
                    $e,
                );
            }
            if (! $row instanceof \stdClass) {
                throw new PublicationException('grant_changed', 409, "Manifest grant '{$grantId}' row invalid.", ['grantId' => $grantId]);
            }
            $rowConsumer = is_string($row->consumer) ? $row->consumer : '';
            $rowLocHash = is_string($row->location_hash) ? $row->location_hash : '';
            $rowFileRef = is_string($row->file_ref) ? $row->file_ref : '';
            $rowLocale = is_string($row->locale) ? $row->locale : '';
            $rowSha = is_string($row->sha256) ? $row->sha256 : '';
            if (
                $rowConsumer !== $expectedConsumer
                || $rowLocHash !== $expectedLocHash
                || $rowFileRef !== $expectedFileRef
                || $rowLocale !== $expectedLocale
                || ! hash_equals($rowSha, $expectedSha)
            ) {
                throw new PublicationException(
                    'grant_changed',
                    409,
                    "Manifest grant '{$grantId}' placement identity or hash drifted before commit.",
                    ['grantId' => $grantId],
                );
            }
        }
    }

    /**
     * @param  array<string, array<string, int>>  $nodeMap
     * @return array<string, array<string, Revision>>
     */
    private function loadRevisions(SiteScope $scope, array $nodeMap): array
    {
        $out = [];
        foreach ($nodeMap as $nodeId => $locales) {
            foreach ($locales as $locale => $revNum) {
                $out[$nodeId][$locale] = $this->documentRows->read(
                    $scope,
                    new RevisionKey(new DocumentKey($scope, $nodeId, $locale), $revNum),
                );
            }
        }

        return $out;
    }
}
