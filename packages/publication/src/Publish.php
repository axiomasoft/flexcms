<?php

declare(strict_types=1);

namespace FlexCMS\Publication;

use Closure;
use CoreX\Context\Contracts\CurrentWorkScope;
use CoreX\Context\Contracts\DataScopeFactory;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Contracts\WorkScopeRunner;
use CoreX\Messaging\Contracts\Outbox;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\Revision;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\MediaPublication\ConfirmGrantUses;
use FlexCMS\MediaPublication\Contracts\RestrictionJournal;
use FlexCMS\MediaPublication\GrantRef;
use FlexCMS\MediaPublication\Internal\Grants;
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
use FlexCMS\Publication\Internal\GenerationRows;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sole writer of pub_generations, pub_routes, and pub_heads (C4 / T11).
 * Executes atomically in ONE PostgreSQL transaction on the application connection inside WorkScopeRunner:
 * lock auth + head -> idempotent receipt check -> re-verify candidate/permissions/impact/snapshots/grants
 * -> insert generation + routes -> confirm media grants -> CAS head -> audit -> CoreX Outbox::append -> commit.
 */
final class Publish
{
    public function __construct(
        private readonly GenerationRows $generations,
        private readonly DocumentRows $documentRows,
        private readonly CompareImpact $compareImpact,
        private readonly CandidateStore $candidates,
        private readonly Outbox $outbox,
        private readonly ?ConfirmGrantUses $confirmGrantUses = null,
        private readonly ?SnapshotVerifier $snapshotVerifier = null,
        private readonly PublicationAuthorizer $authorizer = new PublicationAuthorizer(),
        private readonly ?PreparePublication $preparer = null,
    ) {}

    /**
     * @param ?Closure(int): void $afterRoutesHook Optional fault-injection hook after route inserts
     * @param ?Closure(int): void $afterHeadSwitchHook Optional fault-injection hook after CAS head switch (before outbox/commit)
     * @param ?Closure(int): void $afterOutboxHook Optional fault-injection hook after Outbox::append (before commit)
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

        $computedInputHash = PreparePublication::computeInputHash(
            scope: $scope,
            purpose: $input->purpose,
            baseGeneration: $input->baseGeneration,
            revisions: $input->normalizedRevisions(),
            impactRef: $input->impactRef,
            manifestRef: $input->manifestRef,
        );

        $work = function () use (
            $scope,
            $viewer,
            $input,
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
                if (!hash_equals($prior['input_hash'], $computedInputHash)) {
                    throw new PublicationException(
                        'idempotency_conflict',
                        409,
                        'Operation key already used with different publication input.',
                        ['operationKey' => $input->operationKey],
                    );
                }

                $priorManifest = $prior['manifest'];
                $priorNodes = is_array($priorManifest['nodes'] ?? null) ? $priorManifest['nodes'] : [];

                return new PublicationReceipt(
                    operationKey: $prior['operation_key'],
                    generation: (int) $prior['generation'],
                    baseGeneration: $prior['base_generation'],
                    revisions: $input->normalizedRevisions() !== [] ? $input->normalizedRevisions() : $priorNodes,
                    manifestHash: $prior['manifest_hash'],
                    impactHash: $prior['impact_hash'],
                    eventId: $prior['event_id'],
                    replayed: true,
                );
            }

            // 4. Resolve and validate server-side PublicationCandidate.
            $candidate = $this->candidates->get($input->manifestRef);
            if ($candidate === null) {
                throw new PublicationException(
                    'candidate_missing',
                    409,
                    'Prepared candidate not found or session lost; run PreparePublication again.',
                );
            }

            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            if ($candidate->expiresAt <= $now) {
                $this->candidates->forget($candidate->candidateId);
                throw new PublicationException('candidate_expired', 409, 'Prepared candidate expired; prepare again.');
            }
            if ($candidate->scope != $scope) {
                throw new PublicationException('hidden', 404, 'Candidate belongs to a different site scope.');
            }
            if ($candidate->ownerId !== $principal->principalId()) {
                throw new PublicationException('candidate_owner_mismatch', 403, 'Candidate belongs to a different principal.');
            }
            if ($candidate->sessionId !== $input->sessionId) {
                throw new PublicationException('candidate_session_mismatch', 409, 'Candidate session mismatch; prepare again.');
            }
            if ($candidate->impactRef !== $input->impactRef || !hash_equals($candidate->inputHash, $computedInputHash)) {
                throw new PublicationException('candidate_input_mismatch', 409, 'Publish input does not match prepared candidate.');
            }
            if (!hash_equals($candidate->permissionVersion, $permVersion)) {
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

            // 6. Re-verify release & theme inside transaction.
            if ($this->preparer !== null) {
                $this->preparer->verifyReleaseAndTheme($scope, $candidate->release, $candidate->theme);
            }

            // 7. Re-verify documents & CompareImpact (including N09 cms_references parity!) inside transaction.
            $activeManifest = $head->generation !== null ? $this->generations->load($scope, $head) : null;
            if ($input->purpose === 'extension_fallback') {
                if ($candidate->fallbackPackage === null || $activeManifest === null || $candidate->manifest->nodes !== $activeManifest->nodes) {
                    throw new PublicationException(
                        'invalid_fallback_diff',
                        403,
                        'Extension fallback cannot alter node revisions or publish drafts.',
                    );
                }
            }
            $this->reverifyDocumentsAndImpact($scope, $viewer, $candidate, $activeManifest);

            // 8. Re-verify external collection snapshots (e.g. Studio Pickup ConfirmPointSnapshot) inside transaction.
            if ($this->snapshotVerifier !== null) {
                foreach ($candidate->manifest->snapshots as $colName => $snap) {
                    $check = $this->snapshotVerifier->confirm($scope, $viewer, (string) $colName, $snap);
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

            // 9. Re-verify ALL manifest media grants (both newly selected and carried-forward) against mga_sources/mga_grants/C10!
            $this->reverifyCarriedForwardGrants($scope, $candidate->manifest);
            if ($candidate->changeSet->grants !== [] && $this->confirmGrantUses !== null) {
                try {
                    $this->confirmGrantUses->handle($scope, $viewer, $candidate->changeSet->grants);
                } catch (Denied $e) {
                    throw new PublicationException(
                        $e->getMessage(),
                        $e->getCode() ?: 409,
                        "Grant confirmation failed: {$e->getMessage()}.",
                        previous: $e,
                    );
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
            if ($afterRoutesHook !== null) {
                $afterRoutesHook($nextGen);
            }

            // 11. Conditional CAS update on pub_heads.
            $advanced = $this->generations->advance($scope, new ExpectedHead($head->generation), $candidate->manifest);
            if (!$advanced) {
                throw new PublicationException('head_cas_failed', 409, 'Failed to advance pub_heads via CAS.');
            }

            if ($afterHeadSwitchHook !== null) {
                $afterHeadSwitchHook($nextGen);
            }

            // 12. Append audit entry inside the SAME transaction (safe technical fields only; no tickets/private paths).
            $connection->table('sys_audit_log')->insert([
                'id' => (string) Str::uuid7(),
                'occurred_at' => $now->format('Y-m-d H:i:s.uP'),
                'actor_type' => 'user',
                'actor_id' => $principal->principalId(),
                'workspace_id' => null,
                'entity_type' => 'cms.site',
                'entity_id' => $scope->siteId,
                'action' => 'publication.'.$input->purpose,
                'changes' => json_encode([
                    'previousGeneration' => $head->generation !== null ? 'g'.$head->generation : 'g0',
                    'generation' => 'g'.$nextGen,
                    'revisions' => $input->normalizedRevisions(),
                    'fallbackPackage' => $candidate->fallbackPackage,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'context' => json_encode([
                    'installationId' => $scope->installationId,
                    'siteId' => $scope->siteId,
                    'operationKey' => $input->operationKey,
                    'manifestHash' => $candidate->manifest->manifestHash,
                    'impactHash' => $candidate->impact->impactHash,
                    'eventId' => $eventId,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'created_at' => $now->format('Y-m-d H:i:s.uP'),
            ]);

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

            if ($afterOutboxHook !== null) {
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
                revisions: $input->normalizedRevisions(),
                manifestHash: $candidate->manifest->manifestHash,
                impactHash: $candidate->impact->impactHash,
                eventId: $eventId,
                replayed: false,
            );
        };

        $connection = $this->generations->db();

        return $connection->transaction(static fn (): PublicationReceipt => app()->bound('sites.data')
            ? app(WorkScopeRunner::class)->run(
                app('sites.data'),
                static fn (): PublicationReceipt => $connection->transaction($work),
            )
            : $work());
    }

    private function reverifyDocumentsAndImpact(
        SiteScope $scope,
        Viewer $viewer,
        PublicationCandidate $candidate,
        ?Manifest $activeManifest,
    ): void {
        $beforeRevs = $activeManifest !== null ? $this->loadRevisions($scope, $activeManifest->nodes) : [];
        $afterRevs = $this->loadRevisions($scope, $candidate->manifest->nodes);

        // Ensure every candidate revision's document_hash still matches what was prepared.
        foreach ($candidate->revisionHashes as $nodeId => $locales) {
            foreach ($locales as $locale => $expectedHash) {
                $actual = $afterRevs[$nodeId][$locale] ?? null;
                if ($actual === null || !hash_equals($expectedHash, $actual->documentHash)) {
                    throw new PublicationException(
                        'revision_changed',
                        409,
                        "Revision {$nodeId}/{$locale} hash diverged before commit.",
                    );
                }
            }
        }

        // Re-run CompareImpact (including N09 cms_references parity) inside the transaction!
        $recheckedImpact = $this->compareImpact->handle(
            $scope,
            $viewer,
            new BeforeAfter(
                baseGeneration: $candidate->baseGeneration,
                beforeRevisions: $beforeRevs,
                afterRevisions: $afterRevs,
                lockedValuesByInstance: $candidate->changeSet->lockedValuesByInstance,
                themeDefaultsByBlock: $candidate->changeSet->themeDefaultsByBlock,
                sourceVersions: $candidate->impact->sourceVersions,
                verifyIndex: true,
            ),
        );

        if (!hash_equals($candidate->impact->impactHash, $recheckedImpact->impactHash)) {
            throw new PublicationException(
                'impact_changed',
                409,
                'Calculated impact changed between preparation and commit; recalculate.',
                ['preparedImpactHash' => $candidate->impact->impactHash, 'actualImpactHash' => $recheckedImpact->impactHash],
            );
        }
    }

    private function reverifyCarriedForwardGrants(SiteScope $scope, Manifest $manifest): void
    {
        if ($manifest->grants === [] || !app()->bound(RestrictionJournal::class)) {
            return;
        }
        $grantsRepo = new Grants(app(RestrictionJournal::class));
        foreach ($manifest->grants as $g) {
            $grantId = (string) ($g['grantId'] ?? '');
            $version = (int) ($g['version'] ?? 1);
            if ($grantId === '') {
                continue;
            }
            try {
                [$source, $row] = $grantsRepo->pair($scope, new GrantRef($grantId, $version), true);
                $grantsRepo->allowed($scope, $source, $row);
            } catch (Denied $e) {
                throw new PublicationException(
                    $e->getMessage(),
                    $e->getCode() ?: 410,
                    "Manifest grant '{$grantId}' failed re-verification before commit: {$e->getMessage()}.",
                    ['grantId' => $grantId],
                    $e,
                );
            }
        }
    }

    /**
     * @param array<string, array<string, int>> $nodeMap
     * @return array<string, array<string, Revision>>
     */
    private function loadRevisions(SiteScope $scope, array $nodeMap): array
    {
        $out = [];
        foreach ($nodeMap as $nodeId => $locales) {
            foreach ($locales as $locale => $revNum) {
                $out[$nodeId][$locale] = $this->documentRows->read(
                    $scope,
                    new RevisionKey(new DocumentKey($scope, (string) $nodeId, (string) $locale), (int) $revNum),
                );
            }
        }

        return $out;
    }
}
