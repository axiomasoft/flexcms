<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Delivery\Bootstrap\Data\ActivationProof;
use FlexCMS\Delivery\Bootstrap\Data\ActivationRequest;
use FlexCMS\Delivery\Bootstrap\Data\InstallLocation;
use FlexCMS\Delivery\Bootstrap\Data\LocalState;
use FlexCMS\Delivery\Bootstrap\Data\SetupInput;
use FlexCMS\Delivery\Bootstrap\Data\SetupResult;
use FlexCMS\Delivery\Bootstrap\Data\TemporaryTarget;
use FlexCMS\Delivery\Trust\ApplyReceipt;
use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\Data\DeliveryRequest;
use FlexCMS\Delivery\Trust\Data\InstallationIdentity;
use FlexCMS\Delivery\Trust\Data\ReleaseExpectation;
use FlexCMS\Delivery\Trust\Data\RequestedAction;
use FlexCMS\Delivery\Trust\Data\RootProposal;
use FlexCMS\Delivery\Trust\Data\SequenceFloor;
use FlexCMS\Delivery\Trust\Data\TrustRoots;
use FlexCMS\Delivery\Trust\Data\VerificationPurpose;
use FlexCMS\Delivery\Trust\Data\VerifiedTrustRoots;
use FlexCMS\Delivery\Trust\DeliveryVerifier;
use FlexCMS\Delivery\Trust\EnvelopeVerifier;
use FlexCMS\Delivery\Trust\LocalPolicy;
use FlexCMS\Delivery\Trust\ReceiptVerifier;
use FlexCMS\Delivery\Trust\ReleaseVerifier;
use FlexCMS\Delivery\Trust\RotateTrust;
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
    private readonly LocalPolicy $localPolicy;

    /** @var (callable(): DateTimeImmutable)|null */
    private $clock;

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
        ?callable $clock = null,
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
        $this->localPolicy = new LocalPolicy();
        $this->clock = $clock;
    }

    /**
     * Verifies and atomically persists a dual-signed trust-root rotation (vN -> vN+1)
     * into private/trust-roots.json and updates LocalState trustVersion/trustSetDigest if present.
     */
    public function rotateTrust(
        InstallLocation $location,
        RootProposal $proposal,
        ?DateTimeImmutable $now = null,
    ): VerifiedTrustRoots {
        $lock = $this->releaseLock->acquire($location, 'rotate-trust');
        try {
            $existing = $this->privateState->load($location);
            $activeRoots = $this->resolveActiveTrustRoots($location, $existing);
            $effectiveNow = $now ?? ($this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC')));

            $verified = (new RotateTrust())->verify($activeRoots, $proposal, $effectiveNow);
            $this->privateState->persistTrustRoots($location, $verified->roots);

            if ($existing !== null) {
                $updated = $existing->with(
                    trustVersion: $verified->version,
                    trustSetDigest: $verified->trustSetDigest,
                );
                $this->privateState->persist($location, $updated);
            }

            return $verified;
        } finally {
            $this->releaseLock->release($lock);
        }
    }

    /**
     * Executes or resumes Stage 0 from an empty directory through verified tree and Stage 1 handoff.
     *
     * @param  (callable(string, ?LocalState): void)|null  $faultHook  Optional crash/fault injector for P5/J1 tests.
     */
    public function run(SetupInput $input, ?callable $faultHook = null, bool $runStageOne = true): SetupResult
    {
        $scrubber = new SecretScrubber($input->secrets());
        $nowFn = $this->clock ?? (
            $input->now !== null
                ? static fn (): DateTimeImmutable => $input->now
                : static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'))
        );
        $location = $input->location;
        $lock = null;
        $state = null;
        $resolvedInput = $input;
        $currentStage = 'preflight';
        $attemptDir = null;
        $includedFilesBeforeHandoff = [];
        $diagnostics = [
            'activationCalls' => 0,
            'lookupCalls' => 0,
            'manifestFetches' => 0,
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
            $lock = $this->releaseLock->acquire($location, $input->operationId ?? ('pending-'.bin2hex(random_bytes(4))));
            $triggerFault('after_lock', null);

            // 3. Load or initialize LocalState under lock, resolve omitted IDs, verify DB env & TrustRoots
            $currentStage = 'intent';
            $existing = $this->privateState->load($location);
            if ($existing === null && $this->privateState->hasEvidenceWithoutState($location)) {
                throw new BootstrapException(
                    'intent',
                    'state_missing_with_existing_evidence',
                    'Private state.json is missing while evidence of a previous operation exists; reconcile before retrying.',
                    'reconcile_missing_state_before_retry',
                );
            }

            $activeRoots = $this->resolveActiveTrustRoots($location, $existing);

            if ($existing !== null) {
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
                $intentHash = $resolvedInput->intentHash();
                if (! hash_equals($existing->intentHash, $intentHash)) {
                    throw new BootstrapException(
                        'intent',
                        'intent_mismatch',
                        'Cannot resume with changed intent (domain, profile, product, release, or DB markers differ).',
                        'restore_original_intent_parameters',
                    );
                }

                // T05-R1-03: Confirm actual live PG app & control identities match persisted installation bindings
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
                // Confirmed fresh first launch: generate any omitted IDs under lock
                $installationId = $input->installationId ?? ('inst-'.bin2hex(random_bytes(8)));
                $activationId = $input->activationId ?? ('act-'.bin2hex(random_bytes(8)));
                $operationId = $input->operationId ?? self::generateUuidV4();
                $resolvedInput = $input->withResolvedIds($installationId, $activationId, $operationId);
                $intentHash = $resolvedInput->intentHash();

                $keypair = $this->privateState->loadOrCreateInstallKeypair($location);
                $state = new LocalState(
                    installationId: $installationId,
                    activationId: $activationId,
                    operationId: $operationId,
                    desiredRelease: $resolvedInput->desiredRelease,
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
                    trustVersion: $activeRoots->version,
                    trustSetDigest: $activeRoots->trustSetDigest,
                    appDbIdentity: $envReport->appDbIdentity,
                    controlDbIdentity: $envReport->controlDbIdentity,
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
            $envelopeVerifier = new EnvelopeVerifier($activeRoots);
            $receiptVerifier = new ReceiptVerifier();
            $releaseVerifier = new ReleaseVerifier($envelopeVerifier);
            $deliveryVerifier = new DeliveryVerifier();

            $identity = new InstallationIdentity(
                installationId: $state->installationId,
                product: $resolvedInput->product,
                profile: $resolvedInput->profile,
                domain: $resolvedInput->domain,
            );

            $publisherIntentHash = self::computePublisherIntentHash(
                $state->intentHash,
                $state->appDbIdentity,
                $state->controlDbIdentity,
            );

            $proof = new ActivationProof(
                activationKey: $resolvedInput->activationKey,
                installationId: $state->installationId,
                installPubKeyB64: $keypair['publicKeyB64'],
                installSecretKeyB64: $keypair['secretKeyB64'],
                intentHash: $publisherIntentHash,
                stage1CommitToken: $resolvedInput->stage1CommitToken ?? $state->stage1CommitToken,
            );

            $activationClient = new ActivationClient($resolvedInput->issuerBaseUrl, $this->transport);
            $cachedReceiptBytes = $state->receiptDigest !== null
                ? $this->privateState->loadVerifiedArtifact($location, 'receipt.json')
                : null;

            $verifiedReceipt = null;
            if ($cachedReceiptBytes !== null && hash_equals((string) $state->receiptDigest, CanonicalJson::sha256($cachedReceiptBytes))) {
                $payload = $envelopeVerifier->verify($cachedReceiptBytes, VerificationPurpose::Entitlement);
                $verifiedReceipt = $receiptVerifier->verify($payload, $identity);

                // T05-R1-11: Always enforce ApplyReceipt sequence guard on cached receipt too!
                $entStream = "entitlement:{$verifiedReceipt->issuer}:{$verifiedReceipt->installationId}";
                $existingFloor = $this->resolveSequenceFloor($state, $entStream);
                $this->applyReceipt->handle($verifiedReceipt, $existingFloor);

                // T05-R1-12: If resuming after Stage 1 completed (stage1CommitToken present), reconcile token with publisher
                if ($state->stage1CommitToken !== null) {
                    $diagnostics['lookupCalls']++;
                    $lookup = $activationClient->lookup($state->activationId, $proof, $resolvedInput->domain);
                    if (! $lookup->found || $lookup->envelope === null) {
                        throw new BootstrapException(
                            'activation',
                            'activation_reconcile_missing',
                            'Previously activated installation was not found during post-Stage-1 reconciliation.',
                            'inspect_publisher_state',
                        );
                    }
                    $freshPayload = $envelopeVerifier->verify($lookup->envelope->rawBytes, VerificationPurpose::Entitlement);
                    $freshReceipt = $receiptVerifier->verify($freshPayload, $identity);
                    $receiptDecision = $this->applyReceipt->handle($freshReceipt, $existingFloor);
                    if (! hash_equals($verifiedReceipt->envelopeDigest, $freshReceipt->envelopeDigest)) {
                        $maxSeq = $state->maxSequence;
                        $seqDig = $state->sequenceDigests;
                        $maxSeq[$entStream] = $receiptDecision->floor->maxSequence;
                        $seqDig[$entStream] = $receiptDecision->floor->lastDigest;
                        $state = $state->with(
                            receiptDigest: $freshReceipt->envelopeDigest,
                            maxSequence: $maxSeq,
                            sequenceDigests: $seqDig,
                        );
                        $this->privateState->persist($location, $state);
                        $this->privateState->persistVerifiedArtifact($location, 'receipt.json', $lookup->envelope->rawBytes);
                        $verifiedReceipt = $freshReceipt;
                    }
                }
            } else {
                $receiptEnvelopeBytes = null;
                if ($state->activationAttempted) {
                    // Previous attempt may have persisted binding at publisher before response was lost -> LOOKUP first!
                    $diagnostics['lookupCalls']++;
                    $lookup = $activationClient->lookup($state->activationId, $proof, $resolvedInput->domain);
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
                        product: $resolvedInput->product,
                        profile: $resolvedInput->profile,
                        domain: $resolvedInput->domain,
                        intentHash: $publisherIntentHash,
                        protocolVersion: 'v1',
                        stage1CommitToken: $resolvedInput->stage1CommitToken ?? $state->stage1CommitToken,
                        dropAfterCommit: $resolvedInput->dropAfterCommit,
                    ), $proof);
                    $receiptEnvelopeBytes = $reply->rawBytes;
                }

                $payload = $envelopeVerifier->verify($receiptEnvelopeBytes, VerificationPurpose::Entitlement);
                $verifiedReceipt = $receiptVerifier->verify($payload, $identity);

                $entStream = "entitlement:{$verifiedReceipt->issuer}:{$verifiedReceipt->installationId}";
                $existingFloor = $this->resolveSequenceFloor($state, $entStream);
                $receiptDecision = $this->applyReceipt->handle($verifiedReceipt, $existingFloor);

                // Persist updated sequence floor atomically with receiptDigest
                $maxSeq = $state->maxSequence;
                $seqDig = $state->sequenceDigests;
                $maxSeq[$entStream] = $receiptDecision->floor->maxSequence;
                $seqDig[$entStream] = $receiptDecision->floor->lastDigest;

                $this->privateState->persistVerifiedArtifact($location, 'receipt.json', $receiptEnvelopeBytes);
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

            // 5. Offline continuation branch (T05-R1-10) vs Online manifest fetch & download
            $platform = [
                'php' => '8.5',
                'laravel' => 13,
                'postgresql' => 17,
                'os' => 'linux',
                'architecture' => php_uname('m') === 'x86_64' ? 'x86_64' : php_uname('m'),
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

            $verifiedTree = null;

            if ($hasLocalVerifiedCandidate) {
                // OFFLINE-CAPABLE CONTINUATION: re-verify saved manifest, policy, floors, and tree with ZERO network calls!
                $currentStage = 'verify_release';
                $verifiedManifest = $this->verifyManifestBytes(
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

                // Verify release (and studio base) sequence floors match persisted evidence
                $this->advanceReleaseFloors($state, $verifiedManifest);

                // Load saved file inventory if persisted
                $savedInventory = $this->loadPersistedInventory($location);

                $currentStage = 'verify_tree';
                try {
                    $verifiedTree = $this->stagingTree->verifyExistingTree(
                        attemptDir: dirname((string) $state->verifiedTreePath),
                        treeDir: (string) $state->verifiedTreePath,
                        manifest: $verifiedManifest,
                        expectedInventory: $savedInventory,
                        requireRunnableProduct: $this->requireRunnableProduct,
                        expectedTreeDigest: $state->verifiedTreeDigest,
                    );
                } catch (BootstrapException $e) {
                    // T05-R1-09: Isolate ONLY our own broken staging attempt & invalidate stale tree state while preserving receipt & floors!
                    $this->invalidateBrokenTreeAttempt($location, $state, $e->errorCode);
                    throw $e;
                }
            } else {
                // ONLINE BRANCH: fetch & verify manifest, persist sequence floors BEFORE writing manifest, verify disk budget & staging BEFORE grant!
                $currentStage = 'verify_release';
                $catalogClient = new CatalogClient($resolvedInput->catalogBaseUrl, $this->transport);
                $diagnostics['manifestFetches']++;
                $manifestBundle = $catalogClient->fetchReleaseManifest($resolvedInput->desiredRelease, $proof, $resolvedInput->domain);

                $verifiedManifest = $this->verifyManifestBytes(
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

                // T05-R1-11: Check and advance BOTH release/studio and base release floors, then persist atomically BEFORE writing manifest files!
                [$maxSeq, $seqDig] = $this->advanceReleaseFloors($state, $verifiedManifest);
                $state = $state->with(
                    maxSequence: $maxSeq,
                    sequenceDigests: $seqDig,
                    stage: 'manifest_verified',
                );
                $this->privateState->persist($location, $state);

                $this->privateState->persistVerifiedArtifact($location, 'manifest.json', $manifestBundle['manifestEnvelope']);
                if ($manifestBundle['baseManifestEnvelope'] !== null) {
                    $this->privateState->persistVerifiedArtifact($location, 'base-manifest.json', $manifestBundle['baseManifestEnvelope']);
                }
                $triggerFault('after_manifest_verified', $state);

                // T05-R1-06: Recalculate disk budget from verified manifest metadata BEFORE delivery grant & download!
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

                // T05-R1-05: Prepare fresh private staging attempt directory BEFORE requesting delivery grant!
                $currentStage = 'staging';
                $attemptId = sprintf('attempt-%03d-%s', $state->attempt, bin2hex(random_bytes(4)));
                $attemptDir = $this->stagingTree->prepareAttemptDir($location, $attemptId);

                // 6. Request signed delivery grant + verify freshness with current clock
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

                // 7. Download archive into pre-created unique fresh attempt directory
                $currentStage = 'download';
                $target = new TemporaryTarget(
                    attemptDir: $attemptDir,
                    archivePath: $attemptDir.'/artifact.zip',
                    maxBytes: $verifiedManifest->size + 1024,
                    timeoutSeconds: 30,
                );
                $download = $catalogClient->fetch($verifiedDelivery, $target, $proof, $resolvedInput->domain);
                $triggerFault('after_download', $state);

                // T05-R1-07: Re-verify delivery grant expiration IMMEDIATELY after download, BEFORE extraction!
                $currentStage = 'verify_delivery';
                $postDownloadNow = $nowFn();
                $deliveryVerifier->assertNotExpired($verifiedDelivery, $postDownloadNow);

                // 8. Verify archive bytes, size, and SHA-256 BEFORE extraction
                $currentStage = 'verify_archive';
                $verifiedArchive = $this->artifactVerifier->verify($verifiedManifest, $download, $verifiedDelivery, $postDownloadNow);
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

                // Persist verified file inventory for deterministic offline re-verification on resume (T05-R1-09)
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

            // 10. Ensure shared configuration & single app key ONCE (drift checked BEFORE writing secrets!)
            $currentStage = 'configuration';
            $configRef = $this->sharedConfig->ensure($resolvedInput, $state, $location);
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
                    overrideCommand: $resolvedInput->stage1Command,
                    expectedPostconditionDigest: $state->postconditionDigest,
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

            if ($state !== null && is_dir($location->privateDir) && is_file($location->statePath())) {
                // Reload latest state in case invalidateBrokenTreeAttempt already cleared verified pointers
                try {
                    $latest = $this->privateState->load($location) ?? $state;
                    $state = $latest->with(errorCode: $errorCode);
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
                operationId: $state?->operationId ?? ($resolvedInput->operationId ?? ''),
                installationId: $state?->installationId ?? ($resolvedInput->installationId ?? ''),
                activationId: $state?->activationId ?? ($resolvedInput->activationId ?? ''),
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

    private function resolveActiveTrustRoots(InstallLocation $location, ?LocalState $existing): TrustRoots
    {
        $persisted = $this->privateState->loadTrustRoots($location);
        if ($persisted !== null) {
            if ($persisted->version < $this->trustRoots->version) {
                throw new TrustException(
                    'trust_version_rollback',
                    'trust_roots',
                    "Persisted trust roots version {$persisted->version} is older than embedded version {$this->trustRoots->version}.",
                    409,
                );
            }
            $active = $persisted;
        } else {
            $active = $this->trustRoots;
        }

        if ($existing !== null) {
            if ($existing->trustVersion > $this->trustRoots->version && $persisted === null) {
                throw new TrustException(
                    'trust_history_gap',
                    'trust_roots',
                    "State expects trust version {$existing->trustVersion}, but persisted trust-roots.json is missing.",
                    409,
                );
            }
            if ($active->version < $existing->trustVersion) {
                throw new TrustException(
                    'trust_version_rollback',
                    'trust_roots',
                    "Active trust roots version {$active->version} regresses below recorded version {$existing->trustVersion}.",
                    409,
                );
            }
            if ($existing->trustSetDigest !== null
                && $active->version === $existing->trustVersion
                && ! hash_equals($existing->trustSetDigest, $active->trustSetDigest)) {
                throw new TrustException(
                    'trust_history_gap',
                    'trust_roots',
                    'Active trust set digest disagrees with persisted state trustSetDigest.',
                    409,
                );
            }
        }

        return $active;
    }

    /**
     * Resolves a SequenceFloor for a stream, halting on history gaps where maxSequence exists without digest evidence.
     */
    private function resolveSequenceFloor(LocalState $state, string $stream): ?SequenceFloor
    {
        $hasSeq = array_key_exists($stream, $state->maxSequence);
        $hasDig = array_key_exists($stream, $state->sequenceDigests);

        if ($hasSeq && ! $hasDig) {
            throw new TrustException(
                'sequence_history_gap',
                'sequence_guard',
                "Sequence floor for '{$stream}' lacks matching digest evidence; halting until verified.",
                409,
                ['stream' => $stream],
            );
        }
        if (! $hasSeq && $hasDig) {
            throw new TrustException(
                'sequence_history_gap',
                'sequence_guard',
                "Sequence digest for '{$stream}' lacks matching maxSequence floor; halting until verified.",
                409,
                ['stream' => $stream],
            );
        }
        if (! $hasSeq) {
            return null;
        }

        return new SequenceFloor($stream, $state->maxSequence[$stream], $state->sequenceDigests[$stream]);
    }

    /**
     * Verifies and computes updated sequence floors for a manifest (and its base publisher manifest for studio builds).
     *
     * @return array{0: array<string, int>, 1: array<string, string>}
     */
    private function advanceReleaseFloors(LocalState $state, \FlexCMS\Delivery\Trust\Data\VerifiedManifest $manifest): array
    {
        $maxSeq = $state->maxSequence;
        $seqDig = $state->sequenceDigests;

        if ($manifest->isStudio && $manifest->baseManifest !== null) {
            $base = $manifest->baseManifest;
            $baseStream = 'release:'.$base->issuer.':'.$base->profile;
            $baseFloor = $this->resolveSequenceFloor($state, $baseStream);
            $baseDecision = $this->sequenceGuard->compare($baseFloor, $baseStream, $base->sequence, $base->envelopeDigest);
            if (! $baseDecision->isAccepted()) {
                throw new TrustException(
                    $baseDecision->status,
                    'verify_release',
                    "Base publisher release sequence {$base->sequence} rejected ({$baseDecision->status}).",
                    409,
                );
            }
            $maxSeq[$baseStream] = $baseDecision->nextFloor->maxSequence;
            $seqDig[$baseStream] = $baseDecision->nextFloor->lastDigest;
        }

        $relStream = ($manifest->isStudio ? 'studio:' : 'release:')
            .$manifest->issuer.':'.$manifest->profile;
        $existingRelFloor = $this->resolveSequenceFloor($state, $relStream);
        $relSeqDecision = $this->sequenceGuard->compare(
            $existingRelFloor,
            $relStream,
            $manifest->sequence,
            $manifest->envelopeDigest,
        );
        if (! $relSeqDecision->isAccepted()) {
            throw new TrustException(
                $relSeqDecision->status,
                'verify_release',
                "Release sequence {$manifest->sequence} rejected ({$relSeqDecision->status}).",
                409,
            );
        }
        $maxSeq[$relStream] = $relSeqDecision->nextFloor->maxSequence;
        $seqDig[$relStream] = $relSeqDecision->nextFloor->lastDigest;

        return [$maxSeq, $seqDig];
    }

    /**
     * @param  array{php: string, laravel: int, postgresql: int, os: string, architecture: string}  $platform
     * @param  list<string>  $allowedStudioIssuers
     * @param  list<string>  $grantedReleases
     */
    private function verifyManifestBytes(
        string $manifestRaw,
        ?string $baseManifestRaw,
        TrustRoots $activeRoots,
        EnvelopeVerifier $envelopeVerifier,
        ReleaseVerifier $releaseVerifier,
        SetupInput $input,
        array $platform,
        DateTimeImmutable $now,
        array $allowedStudioIssuers,
        array $grantedReleases,
        bool $offlineLocalCopy,
    ): \FlexCMS\Delivery\Trust\Data\VerifiedManifest {
        $manifestMeta = CanonicalJson::decodeStrict($manifestRaw);
        $manifestKid = is_array($manifestMeta) && is_string($manifestMeta['kid'] ?? null) ? $manifestMeta['kid'] : '';
        $manifestKey = $activeRoots->findKey($manifestKid);
        $manifestPurpose = ($manifestKey !== null && $manifestKey->role === 'studio_release')
            ? VerificationPurpose::StudioRelease
            : VerificationPurpose::Release;

        $manifestPayload = $envelopeVerifier->verify($manifestRaw, $manifestPurpose);
        $releaseExpectation = new ReleaseExpectation(
            product: $input->product,
            profile: $input->profile,
            platform: $platform,
            now: $now,
            allowStudio: $input->allowStudio,
            allowedStudioIssuers: $allowedStudioIssuers,
            grantedReleases: $grantedReleases,
            baseManifestEnvelopeBytes: $baseManifestRaw,
            offlineLocalCopy: $offlineLocalCopy,
            desiredRelease: $input->desiredRelease,
        );

        return $releaseVerifier->verify($manifestPayload, $releaseExpectation);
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

    public static function computePublisherIntentHash(
        string $intentHash,
        ?string $appDbIdentity,
        ?string $controlDbIdentity,
    ): string {
        if ($appDbIdentity === null && $controlDbIdentity === null) {
            return $intentHash;
        }

        return hash('sha256', "flexcms-env-intent\0{$intentHash}\0".($appDbIdentity ?? '')."\0".($controlDbIdentity ?? ''));
    }

    private static function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
