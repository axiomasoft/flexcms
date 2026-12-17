<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Delivery\Bootstrap\Data\ActivationProof;
use FlexCMS\Delivery\Bootstrap\Data\ActivationRequest;
use FlexCMS\Delivery\Bootstrap\Data\LocalState;
use FlexCMS\Delivery\Bootstrap\Data\SetupInput;
use FlexCMS\Delivery\Bootstrap\Data\SetupResult;
use FlexCMS\Delivery\Bootstrap\Data\TemporaryTarget;
use FlexCMS\Delivery\Trust\ApplyReceipt;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\Data\DeliveryRequest;
use FlexCMS\Delivery\Trust\Data\InstallationIdentity;
use FlexCMS\Delivery\Trust\Data\ReleaseExpectation;
use FlexCMS\Delivery\Trust\Data\SequenceDecision;
use FlexCMS\Delivery\Trust\Data\SequenceFloor;
use FlexCMS\Delivery\Trust\Data\TrustRoots;
use FlexCMS\Delivery\Trust\Data\VerificationPurpose;
use FlexCMS\Delivery\Trust\DeliveryVerifier;
use FlexCMS\Delivery\Trust\EnvelopeVerifier;
use FlexCMS\Delivery\Trust\ReceiptVerifier;
use FlexCMS\Delivery\Trust\ReleaseVerifier;
use FlexCMS\Delivery\Trust\SequenceGuard;
use FlexCMS\Delivery\Trust\TrustException;

final class Setup
{
    private readonly Preflight $preflight;
    private readonly ReleaseLock $releaseLock;
    private readonly PrivateState $privateState;
    private readonly ArtifactVerifier $artifactVerifier;
    private readonly StagingTree $stagingTree;
    private readonly SharedConfiguration $sharedConfig;
    private readonly StageOne $stageOne;
    private readonly HttpTransport $transport;
    private readonly SequenceGuard $sequenceGuard;
    private readonly ApplyReceipt $applyReceipt;

    public function __construct(
        private readonly TrustRoots $trustRoots,
        ?Preflight $preflight = null,
        ?ReleaseLock $releaseLock = null,
        ?PrivateState $privateState = null,
        ?HttpTransport $transport = null,
        ?ArtifactVerifier $artifactVerifier = null,
        ?StagingTree $stagingTree = null,
        ?SharedConfiguration $sharedConfig = null,
        ?StageOne $stageOne = null,
        private readonly bool $requireRunnableProduct = true,
    ) {
        $this->preflight = $preflight ?? new Preflight();
        $this->releaseLock = $releaseLock ?? new ReleaseLock();
        $this->privateState = $privateState ?? new PrivateState();
        $this->transport = $transport ?? new HttpTransport();
        $this->artifactVerifier = $artifactVerifier ?? new ArtifactVerifier();
        $this->stagingTree = $stagingTree ?? new StagingTree();
        $this->sharedConfig = $sharedConfig ?? new SharedConfiguration($this->privateState);
        $this->stageOne = $stageOne ?? new StageOne($this->releaseLock);
        $this->sequenceGuard = new SequenceGuard();
        $this->applyReceipt = new ApplyReceipt($this->sequenceGuard);
    }

    /**
     * Executes or resumes Stage 0 from an empty directory through verified tree and Stage 1 handoff.
     *
     * @param  (callable(string, ?LocalState): void)|null  $faultHook  Optional crash/fault injector for P5/J1 tests.
     */
    public function run(SetupInput $input, ?callable $faultHook = null, bool $runStageOne = true): SetupResult
    {
        $scrubber = new SecretScrubber($input->secrets());
        $now = $input->now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $location = $input->location;
        $lock = null;
        $state = null;
        $currentStage = 'preflight';
        $attemptDir = null;
        $includedFilesBeforeHandoff = [];
        $diagnostics = [
            'activationCalls' => 0,
            'lookupCalls' => 0,
            'deliveryGrants' => 0,
        ];

        $triggerFault = static function (string $point, ?LocalState $s) use ($faultHook): void {
            if ($faultHook !== null) {
                $faultHook($point, $s);
            }
        };

        try {
            // 1. Preflight checks BEFORE lock or network
            $envReport = $this->preflight->inspect($input);
            $includedFilesBeforeHandoff = $envReport->includedFiles;
            if (! $envReport->passed) {
                throw new BootstrapException(
                    stage: 'preflight',
                    errorCode: $envReport->firstErrorCode ?? 'preflight_failed',
                    message: implode('; ', $envReport->errors),
                    operatorAction: 'fix_environment_before_activation',
                );
            }
            $triggerFault('after_preflight', null);

            // 2. Exclusive installation lock
            $currentStage = 'lock';
            $lock = $this->releaseLock->acquire($location, $input->operationId);
            $triggerFault('after_lock', null);

            // 3. Load or initialize LocalState + installation Ed25519 keypair
            $currentStage = 'intent';
            $keypair = $this->privateState->loadOrCreateInstallKeypair($location);
            $intentHash = $input->intentHash();
            $existing = $this->privateState->load($location);

            if ($existing !== null) {
                if ($existing->installationId !== $input->installationId
                    || $existing->activationId !== $input->activationId) {
                    throw new BootstrapException(
                        'intent',
                        'intent_identity_mismatch',
                        'Existing private state belongs to a different installationId or activationId.',
                        'resume_with_original_identity_or_clean_unused_dir',
                    );
                }
                if (! hash_equals($existing->intentHash, $intentHash)) {
                    throw new BootstrapException(
                        'intent',
                        'intent_mismatch',
                        'Cannot resume with changed intent (domain, profile, product, release, or DB markers differ).',
                        'restore_original_intent_parameters',
                    );
                }
                $state = $existing->with(
                    attempt: $existing->attempt + 1,
                    clearErrorCode: true,
                    installPubKey: $existing->installPubKey ?? $keypair['publicKeyB64'],
                );
            } else {
                $state = new LocalState(
                    installationId: $input->installationId,
                    activationId: $input->activationId,
                    operationId: $input->operationId,
                    desiredRelease: $input->desiredRelease,
                    activeRelease: null,
                    intentHash: $intentHash,
                    receiptDigest: null,
                    maxSequence: [],
                    verified: null,
                    stage: 'intent_saved',
                    attempt: 1,
                    postconditionDigest: null,
                    errorCode: null,
                    activationAttempted: false,
                    installPubKey: $keypair['publicKeyB64'],
                    trustVersion: $this->trustRoots->version,
                );
            }

            $this->privateState->persist($location, $state);
            $this->privateState->appendDiagnosticLog($location, [
                'stage' => 'intent_saved',
                'operationId' => $state->operationId,
                'installationId' => $state->installationId,
                'attempt' => $state->attempt,
            ], $scrubber);
            $triggerFault('after_intent_saved', $state);

            // 4. Activation / Reconcile with isolated Test Publisher
            $currentStage = 'activation';
            $envelopeVerifier = new EnvelopeVerifier($this->trustRoots);
            $receiptVerifier = new ReceiptVerifier();
            $releaseVerifier = new ReleaseVerifier($envelopeVerifier);
            $deliveryVerifier = new DeliveryVerifier();

            $identity = new InstallationIdentity(
                installationId: $state->installationId,
                product: $input->product,
                profile: $input->profile,
                domain: $input->domain,
            );

            $proof = new ActivationProof(
                activationKey: $input->activationKey,
                installationId: $state->installationId,
                installPubKeyB64: $keypair['publicKeyB64'],
                installSecretKeyB64: $keypair['secretKeyB64'],
                intentHash: $state->intentHash,
                stage1CommitToken: $input->stage1CommitToken ?? $state->stage1CommitToken,
            );

            $activationClient = new ActivationClient($input->issuerBaseUrl, $this->transport);
            $cachedReceiptBytes = $state->receiptDigest !== null
                ? $this->privateState->loadVerifiedArtifact($location, 'receipt.json')
                : null;

            $verifiedReceipt = null;
            if ($cachedReceiptBytes !== null && hash_equals((string) $state->receiptDigest, CanonicalJson::sha256($cachedReceiptBytes))) {
                $payload = $envelopeVerifier->verify($cachedReceiptBytes, VerificationPurpose::Entitlement);
                $verifiedReceipt = $receiptVerifier->verify($payload, $identity);
            } else {
                $receiptEnvelopeBytes = null;
                if ($state->activationAttempted) {
                    // Previous attempt may have persisted binding at publisher before response was lost -> LOOKUP first!
                    $diagnostics['lookupCalls']++;
                    $lookup = $activationClient->lookup($state->activationId, $proof, $input->domain);
                    if ($lookup->found && $lookup->envelope !== null) {
                        $receiptEnvelopeBytes = $lookup->envelope->rawBytes;
                    }
                }

                if ($receiptEnvelopeBytes === null) {
                    // Mark activationAttempted BEFORE sending POST so any crash/drop triggers lookup on resume
                    $state = $state->with(stage: 'activating', activationAttempted: true);
                    $this->privateState->persist($location, $state);
                    $triggerFault('before_activation_post', $state);

                    $diagnostics['activationCalls']++;
                    $reply = $activationClient->activate(new ActivationRequest(
                        activationId: $state->activationId,
                        installationId: $state->installationId,
                        product: $input->product,
                        profile: $input->profile,
                        domain: $input->domain,
                        intentHash: $state->intentHash,
                        protocolVersion: 'v1',
                        stage1CommitToken: $input->stage1CommitToken ?? $state->stage1CommitToken,
                        dropAfterCommit: $input->dropAfterCommit,
                    ), $proof);
                    $receiptEnvelopeBytes = $reply->rawBytes;
                }

                $payload = $envelopeVerifier->verify($receiptEnvelopeBytes, VerificationPurpose::Entitlement);
                $verifiedReceipt = $receiptVerifier->verify($payload, $identity);

                $entStream = "entitlement:{$verifiedReceipt->issuer}:{$verifiedReceipt->installationId}";
                $existingFloor = isset($state->maxSequence[$entStream], $state->sequenceDigests[$entStream])
                    ? new SequenceFloor($entStream, $state->maxSequence[$entStream], $state->sequenceDigests[$entStream])
                    : null;
                $receiptDecision = $this->applyReceipt->handle($verifiedReceipt, $existingFloor);

                $this->privateState->persistVerifiedArtifact($location, 'receipt.json', $receiptEnvelopeBytes);
                $maxSeq = $state->maxSequence;
                $seqDig = $state->sequenceDigests;
                $maxSeq[$entStream] = $receiptDecision->floor->maxSequence;
                $seqDig[$entStream] = $receiptDecision->floor->lastDigest;

                $state = $state->with(
                    receiptDigest: $verifiedReceipt->envelopeDigest,
                    maxSequence: $maxSeq,
                    sequenceDigests: $seqDig,
                    stage: 'activated',
                    activationAttempted: true,
                );
                $this->privateState->persist($location, $state);
                $this->privateState->appendDiagnosticLog($location, [
                    'stage' => 'activated',
                    'operationId' => $state->operationId,
                    'receiptId' => $verifiedReceipt->receiptId,
                    'sequence' => $verifiedReceipt->sequence,
                ], $scrubber);
                $triggerFault('after_activated', $state);
            }

            // 5. Fetch & verify release manifest (+ base manifest for studio builds) and sequence guard
            $currentStage = 'verify_release';
            $catalogClient = new CatalogClient($input->catalogBaseUrl, $this->transport);
            $manifestBundle = $catalogClient->fetchReleaseManifest($input->desiredRelease, $proof, $input->domain);

            $manifestRaw = $manifestBundle['manifestEnvelope'];
            $manifestMeta = CanonicalJson::decodeStrict($manifestRaw);
            $manifestKid = is_array($manifestMeta) && is_string($manifestMeta['kid'] ?? null) ? $manifestMeta['kid'] : '';
            $manifestKey = $this->trustRoots->findKey($manifestKid);
            $manifestPurpose = ($manifestKey !== null && $manifestKey->role === 'studio_release')
                ? VerificationPurpose::StudioRelease
                : VerificationPurpose::Release;

            $manifestPayload = $envelopeVerifier->verify($manifestRaw, $manifestPurpose);
            $releaseExpectation = new ReleaseExpectation(
                product: $input->product,
                profile: $input->profile,
                platform: [
                    'php' => '8.5',
                    'laravel' => 13,
                    'postgresql' => 17,
                    'os' => 'linux',
                    'architecture' => php_uname('m') === 'x86_64' ? 'x86_64' : php_uname('m'),
                ],
                now: $now,
                allowStudio: $input->allowStudio,
                allowedStudioIssuers: $input->allowedStudioIssuers !== []
                    ? $input->allowedStudioIssuers
                    : $this->trustRoots->allowedStudioIssuers,
                grantedReleases: $verifiedReceipt->grantedReleases,
                baseManifestEnvelopeBytes: $manifestBundle['baseManifestEnvelope'],
            );
            $verifiedManifest = $releaseVerifier->verify($manifestPayload, $releaseExpectation);

            $relStream = ($verifiedManifest->isStudio ? 'studio:' : 'release:')
                .$verifiedManifest->issuer.':'.$verifiedManifest->profile;
            $existingRelFloor = isset($state->maxSequence[$relStream], $state->sequenceDigests[$relStream])
                ? new SequenceFloor($relStream, $state->maxSequence[$relStream], $state->sequenceDigests[$relStream])
                : null;
            $relSeqDecision = $this->sequenceGuard->compare(
                $existingRelFloor,
                $relStream,
                $verifiedManifest->sequence,
                $verifiedManifest->envelopeDigest,
            );
            if (! $relSeqDecision->isAccepted()) {
                throw new TrustException(
                    $relSeqDecision->status,
                    'verify_release',
                    "Release sequence {$verifiedManifest->sequence} rejected ({$relSeqDecision->status}).",
                    409,
                );
            }

            $this->privateState->persistVerifiedArtifact($location, 'manifest.json', $manifestRaw);
            if ($manifestBundle['baseManifestEnvelope'] !== null) {
                $this->privateState->persistVerifiedArtifact($location, 'base-manifest.json', $manifestBundle['baseManifestEnvelope']);
            }

            $maxSeq = $state->maxSequence;
            $seqDig = $state->sequenceDigests;
            $maxSeq[$relStream] = $relSeqDecision->nextFloor->maxSequence;
            $seqDig[$relStream] = $relSeqDecision->nextFloor->lastDigest;

            // Check if a previously verified staging tree already matches exact manifest + artifact digest
            $verifiedTree = null;
            if ($state->verified !== null
                && $state->verifiedTreePath !== null
                && $state->verified['releaseId'] === $verifiedManifest->releaseId
                && hash_equals($state->verified['manifestDigest'], $verifiedManifest->envelopeDigest)
                && hash_equals($state->verified['artifactDigest'], $verifiedManifest->artifactDigest)
                && is_dir($state->verifiedTreePath)) {
                $currentStage = 'verify_tree';
                $verifiedTree = $this->stagingTree->verifyExistingTree(
                    attemptDir: dirname($state->verifiedTreePath),
                    treeDir: $state->verifiedTreePath,
                    manifest: $verifiedManifest,
                    expectedInventory: $manifestBundle['expectedInventory'],
                    requireRunnableProduct: $this->requireRunnableProduct,
                );
            } else {
                // 6. Request signed delivery grant + verify freshness + download to unique attempt dir
                $currentStage = 'delivery_grant';
                $deliveryRequest = new DeliveryRequest(
                    installationId: $state->installationId,
                    releaseId: $verifiedManifest->releaseId,
                    packageId: null,
                    expectedDigest: $verifiedManifest->artifactDigest,
                    now: $now,
                );
                $diagnostics['deliveryGrants']++;
                $deliveryReply = $catalogClient->grant($deliveryRequest, $proof, $input->domain);
                $deliveryPayload = $envelopeVerifier->verify($deliveryReply->rawBytes, VerificationPurpose::Delivery);
                $verifiedDelivery = $deliveryVerifier->verify($deliveryPayload, $deliveryRequest);
                $triggerFault('after_delivery_grant', $state);

                // 7. Download archive into unique fresh attempt directory (never reused)
                $currentStage = 'download';
                $attemptId = sprintf('attempt-%03d-%s', $state->attempt, bin2hex(random_bytes(4)));
                $attemptDir = $location->stagingDir.'/'.$attemptId;
                $target = new TemporaryTarget(
                    attemptDir: $attemptDir,
                    archivePath: $attemptDir.'/artifact.zip',
                    maxBytes: $verifiedManifest->size + 1024,
                    timeoutSeconds: 30,
                );
                $download = $catalogClient->fetch($verifiedDelivery, $target, $proof, $input->domain);
                $triggerFault('after_download', $state);

                // 8. Verify archive bytes, size, and SHA-256 BEFORE extraction
                $currentStage = 'verify_archive';
                $verifiedArchive = $this->artifactVerifier->verify($verifiedManifest, $download, $verifiedDelivery);
                $triggerFault('after_archive_verified', $state);

                // 9. Extract & verify staging tree in private attempt directory
                $currentStage = 'verify_tree';
                $verifiedTree = $this->stagingTree->prepare(
                    archive: $verifiedArchive,
                    manifest: $verifiedManifest,
                    location: $location,
                    attemptId: $attemptId,
                    expectedInventory: $manifestBundle['expectedInventory'],
                    requireRunnableProduct: $this->requireRunnableProduct,
                );
                // Archive no longer needed once tree is verified; remove archive file inside attemptDir
                @unlink($target->archivePath);
                $attemptDir = null; // Verified tree is now owned by state, do not purge on later stage error

                $verifiedBlock = [
                    'releaseId' => $verifiedManifest->releaseId,
                    'manifestDigest' => $verifiedManifest->envelopeDigest,
                    'artifactDigest' => $verifiedManifest->artifactDigest,
                    'receiptDigest' => $verifiedReceipt->envelopeDigest,
                ];
                $postDigest = LocalState::computePostconditionDigest($verifiedBlock);

                $state = $state->with(
                    maxSequence: $maxSeq,
                    sequenceDigests: $seqDig,
                    verified: $verifiedBlock,
                    stage: 'verified',
                    postconditionDigest: $postDigest,
                    verifiedTreePath: $verifiedTree->treeDir,
                    verifiedTreeDigest: $verifiedTree->treeDigest,
                );
                $this->privateState->persist($location, $state);
                $this->privateState->appendDiagnosticLog($location, [
                    'stage' => 'verified',
                    'operationId' => $state->operationId,
                    'releaseId' => $verifiedManifest->releaseId,
                    'postconditionDigest' => $postDigest,
                ], $scrubber);
                $triggerFault('after_tree_verified', $state);
            }

            // 10. Ensure shared configuration & single app key ONCE
            $currentStage = 'configuration';
            $configRef = $this->sharedConfig->ensure($input, $state, $location);
            $triggerFault('after_app_key_before_state', $state);

            $state = $state->with(
                stage: 'configured',
                appKeyFingerprint: $configRef->appKeyFingerprint,
                configDigest: $configRef->configDigest,
            );
            $this->privateState->persist($location, $state);
            $triggerFault('after_configured', $state);

            // Capture actual included files right before Stage 1 handoff
            $includedFilesBeforeHandoff = get_included_files();

            // 11. Handoff to Stage 1 in a separate CLI process (only child may load vendor/autoload.php)
            $stageResult = null;
            if ($runStageOne) {
                $currentStage = 'stage1_handoff';
                $stageResult = $this->stageOne->start(
                    tree: $verifiedTree,
                    operationId: $state->operationId,
                    config: $configRef,
                    location: $location,
                    lock: $lock,
                    scrubber: $scrubber,
                    overrideCommand: $input->stage1Command,
                );

                $state = $state->with(
                    stage: 'handed_off',
                    stage1CommitToken: $stageResult->stage1CommitToken ?? $state->stage1CommitToken,
                );
                $this->privateState->persist($location, $state);
                $this->privateState->appendDiagnosticLog($location, [
                    'stage' => 'handed_off',
                    'operationId' => $state->operationId,
                    'releaseId' => $verifiedTree->releaseId,
                    'exitCode' => $stageResult->exitCode,
                ], $scrubber);
            }

            return new SetupResult(
                ok: true,
                stage: $state->stage,
                errorCode: null,
                operatorAction: $runStageOne ? 'stage1_completed_verify_readiness' : 'proceed_to_stage1',
                message: 'Stage 0 completed and verified tree is ready.',
                operationId: $state->operationId,
                installationId: $state->installationId,
                activationId: $state->activationId,
                verifiedTreePath: $verifiedTree->treeDir,
                configPath: $configRef->configPath,
                privateStatePath: $location->statePath(),
                localState: $state,
                stageResult: $stageResult,
                includedFilesBeforeHandoff: $includedFilesBeforeHandoff,
                diagnostics: $diagnostics,
            );
        } catch (BootstrapException|TrustException $e) {
            if ($attemptDir !== null) {
                $this->stagingTree->cleanupAttempt($attemptDir);
            }
            $stage = $e instanceof BootstrapException ? $e->stage : $currentStage;
            $errorCode = $e->errorCode;
            $action = $e instanceof BootstrapException ? $e->operatorAction : 'verify_trust_and_retry';
            $cleanMessage = $scrubber->scrub($e->getMessage());

            if ($state !== null && is_dir($location->privateDir)) {
                $state = $state->with(errorCode: $errorCode);
                try {
                    $this->privateState->persist($location, $state);
                    $this->privateState->appendDiagnosticLog($location, [
                        'stage' => $stage,
                        'errorCode' => $errorCode,
                        'operationId' => $state->operationId,
                        'attempt' => $state->attempt,
                    ], $scrubber);
                } catch (BootstrapException|TrustException) {
                    // Best-effort error state recording
                }
            }

            return new SetupResult(
                ok: false,
                stage: $stage,
                errorCode: $errorCode,
                operatorAction: $action,
                message: $cleanMessage,
                operationId: $state?->operationId ?? $input->operationId,
                installationId: $state?->installationId ?? $input->installationId,
                activationId: $state?->activationId ?? $input->activationId,
                verifiedTreePath: $state?->verifiedTreePath,
                configPath: $state?->configDigest !== null ? $location->sharedConfigPath() : null,
                privateStatePath: is_file($location->statePath()) ? $location->statePath() : null,
                localState: $state,
                stageResult: null,
                includedFilesBeforeHandoff: $includedFilesBeforeHandoff,
                diagnostics: $diagnostics,
            );
        } finally {
            if ($lock !== null && $lock->isHeld()) {
                $this->releaseLock->release($lock);
            }
        }
    }
}
