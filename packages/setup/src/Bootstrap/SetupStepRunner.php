<?php

declare(strict_types=1);

namespace FlexCMS\Setup\Bootstrap;

use DateTimeImmutable;
use FlexCMS\Bootstrapper\BootstrapException;
use FlexCMS\Bootstrapper\Data\EnvironmentReport;
use FlexCMS\Bootstrapper\Data\SetupInput;
use FlexCMS\Bootstrapper\Data\VerifiedTree;
use FlexCMS\Bootstrapper\HttpTransport;
use FlexCMS\Bootstrapper\Preflight;
use FlexCMS\Bootstrapper\StagingTree;
use FlexCMS\Trust\Clients\CatalogClient;
use FlexCMS\Trust\Clients\Data\ActivationProof;
use FlexCMS\Trust\Clients\Data\InstallLocation;
use FlexCMS\Trust\Clients\Data\LocalState;
use FlexCMS\Trust\Clients\Data\TemporaryTarget;
use FlexCMS\Trust\Clients\DeliveryVerifier;
use FlexCMS\Trust\Clients\LocalPolicy;
use FlexCMS\Trust\Clients\PrivateState;
use FlexCMS\Trust\Clients\SecretScrubber;
use FlexCMS\Trust\Verify\CanonicalJson;
use FlexCMS\Trust\Verify\Data\DeliveryRequest;
use FlexCMS\Trust\Verify\Data\InstallationIdentity;
use FlexCMS\Trust\Verify\Data\RequestedAction;
use FlexCMS\Trust\Verify\Data\TrustRoots;
use FlexCMS\Trust\Verify\Data\VerificationPurpose;
use FlexCMS\Trust\Verify\Data\VerifiedReceipt;
use FlexCMS\Trust\Verify\EnvelopeVerifier;
use FlexCMS\Trust\Verify\ReleaseVerifier;
use FlexCMS\Trust\Verify\TrustException;

/**
 * Executes Stage 0 installation steps: state initialization/resume verification,
 * offline/online manifest & artifact staging verification, and shared config cleanup.
 * Zero external dependencies.
 */
final readonly class SetupStepRunner
{
    public function __construct(
        private Preflight $preflight,
        private PrivateState $privateState,
        private HttpTransport $transport,
        private StagingTree $stagingTree,
        private LocalPolicy $localPolicy,
        private SetupActivationFlow $activationFlow,
        private bool $requireRunnableProduct = true,
    ) {}

    /**
     * Loads and validates existing LocalState or initializes fresh state under lock.
     *
     * @param  callable(): string  $uuidFactory
     * @return array{input: SetupInput, state: LocalState, keypair: array{publicKeyB64: string, secretKeyB64: string}, activeRoots: TrustRoots}
     */
    public function resolveOrInitializeState(
        InstallLocation $location,
        SetupInput $input,
        EnvironmentReport $envReport,
        callable $uuidFactory,
    ): array {
        $existing = $this->privateState->load($location);
        if (! $existing instanceof LocalState && $this->privateState->hasEvidenceWithoutState($location)) {
            throw new BootstrapException(
                'intent',
                'state_missing_with_existing_evidence',
                'Private state.json is missing while evidence of a previous operation exists; reconcile before retrying.',
                'reconcile_missing_state_before_retry',
            );
        }

        $activeRoots = $this->activationFlow->resolveActiveTrustRoots($location, $existing);

        if ($existing instanceof LocalState) {
            if (($input->installationId !== null && $input->installationId !== $existing->installationId)
                || ($input->activationId !== null && $input->activationId !== $existing->activationId)
                || ($input->operationId !== null && $input->operationId !== $existing->operationId)) {
                throw new BootstrapException(
                    'intent',
                    'intent_identity_mismatch',
                    'Existing private state belongs to a different installationId, activationId, or operationId.',
                    'resume_with_original_identity_or_clean_unused_dir',
                );
            }

            $resolvedInput = $input->withResolvedIds(
                $existing->installationId,
                $existing->activationId,
                $existing->operationId,
            );
            if (! hash_equals($existing->intentHash, $resolvedInput->intentHash())) {
                throw new BootstrapException(
                    'intent',
                    'intent_mismatch',
                    'Cannot resume with changed intent (domain, profile, product, release, or DB markers differ).',
                    'restore_original_intent_parameters',
                );
            }

            if (($existing->appDbIdentity !== null && $envReport->appDbIdentity !== null && $existing->appDbIdentity !== $envReport->appDbIdentity)
                || ($existing->controlDbIdentity !== null && $envReport->controlDbIdentity !== null && $existing->controlDbIdentity !== $envReport->controlDbIdentity)) {
                throw new BootstrapException(
                    'intent',
                    'environment_db_mismatch',
                    'Actual PostgreSQL app or control database identity does not match persisted installation state; authorized C8 transfer required.',
                    'perform_authorized_c8_transfer',
                );
            }

            if ($existing->stage1CommitToken !== null
                && $resolvedInput->stage1CommitToken !== null
                && ! hash_equals($existing->stage1CommitToken, $resolvedInput->stage1CommitToken)) {
                throw new BootstrapException(
                    'intent',
                    'clone_split_brain',
                    'Provided stage1CommitToken disagrees with previously recorded local Stage 1 token.',
                    'resolve_split_brain_before_resuming',
                );
            }

            $keypair = $this->privateState->loadOrCreateInstallKeypair($location);
            $state = $existing->with(
                attempt: $existing->attempt + 1,
                clearErrorCode: true,
                installPubKey: $existing->installPubKey ?? $keypair['publicKeyB64'],
                trustVersion: $activeRoots->version,
                trustSetDigest: $activeRoots->trustSetDigest,
                appDbIdentity: $existing->appDbIdentity ?? $envReport->appDbIdentity,
                controlDbIdentity: $existing->controlDbIdentity ?? $envReport->controlDbIdentity,
            );
        } else {
            $installationId = $input->installationId ?? ('inst-'.bin2hex(random_bytes(8)));
            $activationId = $input->activationId ?? ('act-'.bin2hex(random_bytes(8)));
            $operationId = $input->operationId ?? $uuidFactory();
            $resolvedInput = $input->withResolvedIds($installationId, $activationId, $operationId);

            $keypair = $this->privateState->loadOrCreateInstallKeypair($location);
            $state = new LocalState(
                installationId: $installationId,
                activationId: $activationId,
                operationId: $operationId,
                desiredRelease: $resolvedInput->desiredRelease,
                activeRelease: null,
                intentHash: $resolvedInput->intentHash(),
                receiptDigest: null,
                maxSequence: [],
                verified: null,
                stage: 'intent_saved',
                attempt: 1,
                postconditionDigest: null,
                errorCode: null,
                activationAttempted: false,
                installPubKey: $keypair['publicKeyB64'],
                trustVersion: $activeRoots->version,
                trustSetDigest: $activeRoots->trustSetDigest,
                appDbIdentity: $envReport->appDbIdentity,
                controlDbIdentity: $envReport->controlDbIdentity,
            );
        }

        return [
            'input' => $resolvedInput,
            'state' => $state,
            'keypair' => $keypair,
            'activeRoots' => $activeRoots,
        ];
    }

    /**
     * Runs either offline local tree re-verification or online manifest fetch, grant, download, and extraction.
     *
     * @param  callable(): DateTimeImmutable  $nowFn
     * @param  callable(string, ?LocalState): void  $triggerFault
     * @param  array<string, int>  $diagnostics
     * @return array{state: LocalState, tree: VerifiedTree}
     */
    public function ensureVerifiedTree(
        InstallLocation $location,
        LocalState $state,
        SetupInput $resolvedInput,
        TrustRoots $activeRoots,
        InstallationIdentity $identity,
        VerifiedReceipt $verifiedReceipt,
        ActivationProof $proof,
        EnvelopeVerifier $envelopeVerifier,
        ReleaseVerifier $releaseVerifier,
        DeliveryVerifier $deliveryVerifier,
        SecretScrubber $scrubber,
        callable $nowFn,
        callable $triggerFault,
        string &$currentStage,
        ?string &$attemptDir,
        array &$diagnostics,
    ): array {
        $platform = [
            'php' => '8.5',
            'laravel' => 13,
            'postgresql' => 17,
            'os' => 'linux',
            'architecture' => php_uname('m'),
        ];
        $allowedStudioIssuers = $resolvedInput->allowedStudioIssuers !== []
            ? $resolvedInput->allowedStudioIssuers
            : $activeRoots->allowedStudioIssuers;

        $cachedManifestBytes = $this->privateState->loadVerifiedArtifact($location, 'manifest.json');
        $cachedBaseManifestBytes = $this->privateState->loadVerifiedArtifact($location, 'base-manifest.json');
        $hasLocalVerifiedCandidate = $state->verified !== null
            && $state->verifiedTreePath !== null
            && $state->verifiedTreeDigest !== null
            && $state->verified['releaseId'] === $resolvedInput->desiredRelease
            && $cachedManifestBytes !== null
            && hash_equals($state->verified['manifestDigest'], CanonicalJson::sha256($cachedManifestBytes));

        if ($hasLocalVerifiedCandidate) {
            $currentStage = 'verify_release';
            $verifiedManifest = $this->activationFlow->verifyManifestBytes(
                manifestRaw: $cachedManifestBytes,
                baseManifestRaw: $cachedBaseManifestBytes,
                activeRoots: $activeRoots,
                envelopeVerifier: $envelopeVerifier,
                releaseVerifier: $releaseVerifier,
                input: $resolvedInput,
                platform: $platform,
                now: $nowFn(),
                allowedStudioIssuers: $allowedStudioIssuers,
                grantedReleases: $verifiedReceipt->grantedReleases,
                offlineLocalCopy: true,
            );

            $offlineDecision = $this->localPolicy->decide(
                $identity,
                $verifiedReceipt,
                new RequestedAction(
                    RequestedAction::ACTION_OFFLINE_LOCAL_COPY,
                    $verifiedManifest->releaseId,
                    $verifiedManifest->baseReleaseId,
                ),
                $nowFn(),
            );
            if (! $offlineDecision->allowed) {
                throw new TrustException($offlineDecision->code, 'verify_release', $offlineDecision->reason, 403);
            }

            $this->activationFlow->advanceReleaseFloors($state, $verifiedManifest);
            $savedInventory = $this->loadPersistedInventory($location);

            $currentStage = 'verify_tree';
            try {
                $verifiedTree = $this->stagingTree->verifyExistingTree(
                    attemptDir: dirname($state->verifiedTreePath),
                    treeDir: $state->verifiedTreePath,
                    manifest: $verifiedManifest,
                    expectedInventory: $savedInventory,
                    requireRunnableProduct: $this->requireRunnableProduct,
                    expectedTreeDigest: $state->verifiedTreeDigest,
                );
            } catch (BootstrapException $e) {
                $this->invalidateBrokenTreeAttempt($location, $state, $e->errorCode);
                throw $e;
            }

            return ['state' => $state, 'tree' => $verifiedTree];
        }

        $currentStage = 'verify_release';
        $catalogClient = new CatalogClient($resolvedInput->catalogBaseUrl, $this->transport);
        $diagnostics['manifestFetches']++;
        $manifestBundle = $catalogClient->fetchReleaseManifest($resolvedInput->desiredRelease, $proof, $resolvedInput->domain);

        $verifiedManifest = $this->activationFlow->verifyManifestBytes(
            manifestRaw: $manifestBundle['manifestEnvelope'],
            baseManifestRaw: $manifestBundle['baseManifestEnvelope'],
            activeRoots: $activeRoots,
            envelopeVerifier: $envelopeVerifier,
            releaseVerifier: $releaseVerifier,
            input: $resolvedInput,
            platform: $platform,
            now: $nowFn(),
            allowedStudioIssuers: $allowedStudioIssuers,
            grantedReleases: $verifiedReceipt->grantedReleases,
            offlineLocalCopy: false,
        );

        [$maxSeq, $seqDig] = $this->activationFlow->advanceReleaseFloors($state, $verifiedManifest);
        $state = $state->with(
            maxSequence: $maxSeq,
            stage: 'manifest_verified',
            sequenceDigests: $seqDig,
        );
        $this->privateState->persist($location, $state);

        $this->privateState->persistVerifiedArtifact($location, 'manifest.json', $manifestBundle['manifestEnvelope']);
        if ($manifestBundle['baseManifestEnvelope'] !== null) {
            $this->privateState->persistVerifiedArtifact($location, 'base-manifest.json', $manifestBundle['baseManifestEnvelope']);
        }
        $triggerFault('after_manifest_verified', $state);

        $manifestRequiredBytes = Preflight::requiredBytesForManifest($verifiedManifest);
        $availableDiskBytes = $this->preflight->availableDiskBytes($location->rootDir);
        if ($availableDiskBytes < $manifestRequiredBytes) {
            throw new BootstrapException(
                'verify_release',
                'insufficient_disk_space',
                "Insufficient free disk space for release '{$verifiedManifest->releaseId}': {$availableDiskBytes} bytes available, {$manifestRequiredBytes} bytes required.",
                'free_disk_space_and_retry',
                ['available' => $availableDiskBytes, 'required' => $manifestRequiredBytes],
            );
        }

        $currentStage = 'staging';
        $attemptId = sprintf('attempt-%03d-%s', $state->attempt, bin2hex(random_bytes(4)));
        $attemptDir = $this->stagingTree->prepareAttemptDir($location, $attemptId);

        $currentStage = 'delivery_grant';
        $deliveryRequest = new DeliveryRequest(
            installationId: $state->installationId,
            releaseId: $verifiedManifest->releaseId,
            packageId: null,
            expectedDigest: $verifiedManifest->artifactDigest,
            now: $nowFn(),
        );
        $diagnostics['deliveryGrants']++;
        $deliveryReply = $catalogClient->grant($deliveryRequest, $proof, $resolvedInput->domain);
        $deliveryPayload = $envelopeVerifier->verify($deliveryReply->rawBytes, VerificationPurpose::Delivery);
        $verifiedDelivery = $deliveryVerifier->verify($deliveryPayload, $deliveryRequest);
        $triggerFault('after_delivery_grant', $state);

        $currentStage = 'download';
        $target = new TemporaryTarget(
            attemptDir: $attemptDir,
            archivePath: $attemptDir.'/artifact.zip',
            maxBytes: $verifiedManifest->size + 1024,
            timeoutSeconds: 30,
        );
        $download = $catalogClient->fetch($verifiedDelivery, $target, $proof, $resolvedInput->domain);
        $triggerFault('after_download', $state);

        $currentStage = 'verify_delivery';
        $postDownloadNow = $nowFn();
        $deliveryVerifier->assertNotExpired($verifiedDelivery, $postDownloadNow);

        $currentStage = 'verify_archive';
        $verifiedArchive = $releaseVerifier->verifyArchive($verifiedManifest, $download->archivePath, $verifiedDelivery, $postDownloadNow);
        $triggerFault('after_archive_verified', $state);

        $currentStage = 'verify_tree';
        $verifiedTree = $this->stagingTree->prepare(
            archive: $verifiedArchive,
            manifest: $verifiedManifest,
            location: $location,
            attemptId: $attemptId,
            expectedInventory: $manifestBundle['expectedInventory'],
            requireRunnableProduct: $this->requireRunnableProduct,
        );
        @unlink($target->archivePath);
        $attemptDir = null;

        $this->privateState->persistVerifiedArtifact(
            $location,
            'tree-inventory.json',
            CanonicalJson::encode($verifiedTree->fileDigests)."\n",
        );

        $verifiedBlock = [
            'releaseId' => $verifiedManifest->releaseId,
            'manifestDigest' => $verifiedManifest->envelopeDigest,
            'artifactDigest' => $verifiedManifest->artifactDigest,
            'receiptDigest' => $verifiedReceipt->envelopeDigest,
        ];
        $postDigest = LocalState::computePostconditionDigest($verifiedBlock);

        $state = $state->with(
            maxSequence: $maxSeq,
            verified: $verifiedBlock,
            stage: 'verified',
            postconditionDigest: $postDigest,
            verifiedTreePath: $verifiedTree->treeDir,
            verifiedTreeDigest: $verifiedTree->treeDigest,
            sequenceDigests: $seqDig,
        );
        $this->privateState->persist($location, $state);
        $this->privateState->appendDiagnosticLog($location, [
            'stage' => 'verified',
            'operationId' => $state->operationId,
            'releaseId' => $verifiedManifest->releaseId,
            'postconditionDigest' => $postDigest,
        ], $scrubber);
        $triggerFault('after_tree_verified', $state);

        return ['state' => $state, 'tree' => $verifiedTree];
    }

    /**
     * @return array<string, string>|null
     */
    private function loadPersistedInventory(InstallLocation $location): ?array
    {
        $raw = $this->privateState->loadVerifiedArtifact($location, 'tree-inventory.json');
        if ($raw === null) {
            return null;
        }
        try {
            $parsed = CanonicalJson::decodeStrict($raw);
        } catch (TrustException) {
            return null;
        }
        if (! is_array($parsed)) {
            return null;
        }
        $inv = [];
        foreach ($parsed as $path => $sha) {
            if (is_string($path) && is_string($sha)) {
                $inv[$path] = $sha;
            }
        }

        return $inv;
    }

    private function invalidateBrokenTreeAttempt(InstallLocation $location, LocalState $state, string $errorCode): void
    {
        if ($state->verifiedTreePath !== null) {
            $brokenAttemptDir = dirname($state->verifiedTreePath);
            $realStaging = realpath($location->stagingDir);
            $realBroken = realpath($brokenAttemptDir);
            if ($realStaging !== false && $realBroken !== false && str_starts_with($realBroken.'/', $realStaging.'/')) {
                $this->stagingTree->cleanupAttempt($realBroken);
            }
        }

        $invalidated = $state->with(
            verified: null,
            keepVerified: false,
            stage: 'activated',
            postconditionDigest: null,
            keepPostconditionDigest: false,
            errorCode: $errorCode,
            verifiedTreePath: null,
            keepVerifiedTreePath: false,
            verifiedTreeDigest: null,
            keepVerifiedTreeDigest: false,
        );
        $this->privateState->persist($location, $invalidated);
    }
}
