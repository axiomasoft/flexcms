<?php

declare(strict_types=1);

namespace FlexCMS\Setup\Bootstrap;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Bootstrapper\BootstrapException;
use FlexCMS\Bootstrapper\Data\LockHandle;
use FlexCMS\Bootstrapper\Data\SetupInput;
use FlexCMS\Bootstrapper\Data\SetupResult;
use FlexCMS\Bootstrapper\HttpTransport;
use FlexCMS\Bootstrapper\Preflight;
use FlexCMS\Bootstrapper\ReleaseLock;
use FlexCMS\Bootstrapper\StageOne;
use FlexCMS\Bootstrapper\StagingTree;
use FlexCMS\Trust\Clients\ApplyReceipt;
use FlexCMS\Trust\Clients\ClientException;
use FlexCMS\Trust\Clients\Data\ActivationProof;
use FlexCMS\Trust\Clients\Data\InstallLocation;
use FlexCMS\Trust\Clients\Data\LocalState;
use FlexCMS\Trust\Clients\DeliveryVerifier;
use FlexCMS\Trust\Clients\LocalPolicy;
use FlexCMS\Trust\Clients\PrivateState;
use FlexCMS\Trust\Clients\SecretScrubber;
use FlexCMS\Trust\Verify\Data\InstallationIdentity;
use FlexCMS\Trust\Verify\Data\RootProposal;
use FlexCMS\Trust\Verify\Data\TrustRoots;
use FlexCMS\Trust\Verify\Data\VerifiedTrustRoots;
use FlexCMS\Trust\Verify\EnvelopeVerifier;
use FlexCMS\Trust\Verify\ReceiptVerifier;
use FlexCMS\Trust\Verify\ReleaseVerifier;
use FlexCMS\Trust\Verify\RotateTrust;
use FlexCMS\Trust\Verify\SequenceGuard;
use FlexCMS\Trust\Verify\TrustException;

final class Setup
{
    private readonly Preflight $preflight;

    private readonly ReleaseLock $releaseLock;

    private readonly PrivateState $privateState;

    private readonly StagingTree $stagingTree;

    private readonly SharedConfiguration $sharedConfig;

    private readonly StageOne $stageOne;

    private readonly HttpTransport $transport;

    private readonly SequenceGuard $sequenceGuard;

    private readonly ApplyReceipt $applyReceipt;

    private readonly LocalPolicy $localPolicy;

    private readonly SetupActivationFlow $activationFlow;

    private readonly SetupStepRunner $stepRunner;

    /** @var (callable(): DateTimeImmutable)|null */
    private $clock;

    /**
     * @param  (callable(): DateTimeImmutable)|null  $clock
     */
    public function __construct(
        private readonly TrustRoots $trustRoots,
        ?Preflight $preflight = null,
        ?ReleaseLock $releaseLock = null,
        ?PrivateState $privateState = null,
        ?HttpTransport $transport = null,
        ?StagingTree $stagingTree = null,
        ?SharedConfiguration $sharedConfig = null,
        ?StageOne $stageOne = null,
        private readonly bool $requireRunnableProduct = true,
        ?callable $clock = null,
    ) {
        $this->preflight = $preflight ?? new Preflight;
        $this->releaseLock = $releaseLock ?? new ReleaseLock;
        $this->privateState = $privateState ?? new PrivateState;
        $this->transport = $transport ?? new HttpTransport;
        $this->stagingTree = $stagingTree ?? new StagingTree;
        $this->sharedConfig = $sharedConfig ?? new SharedConfiguration($this->privateState);
        $this->stageOne = $stageOne ?? new StageOne($this->releaseLock);
        $this->sequenceGuard = new SequenceGuard;
        $this->applyReceipt = new ApplyReceipt($this->sequenceGuard);
        $this->localPolicy = new LocalPolicy;
        $this->clock = $clock;
        $this->activationFlow = new SetupActivationFlow(
            trustRoots: $this->trustRoots,
            privateState: $this->privateState,
            transport: $this->transport,
            sequenceGuard: $this->sequenceGuard,
            applyReceipt: $this->applyReceipt,
        );
        $this->stepRunner = new SetupStepRunner(
            preflight: $this->preflight,
            privateState: $this->privateState,
            transport: $this->transport,
            stagingTree: $this->stagingTree,
            localPolicy: $this->localPolicy,
            activationFlow: $this->activationFlow,
            requireRunnableProduct: $this->requireRunnableProduct,
        );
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
            $activeRoots = $this->activationFlow->resolveActiveTrustRoots($location, $existing);
            $effectiveNow = $now ?? ($this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC')));

            $verified = (new RotateTrust)->verify($activeRoots, $proposal, $effectiveNow);
            $this->privateState->persistTrustRoots($location, $verified->roots);

            if ($existing instanceof LocalState) {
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
            $input->now instanceof DateTimeImmutable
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

            // 3. Load or initialize LocalState under lock
            $currentStage = 'intent';
            $init = $this->stepRunner->resolveOrInitializeState(
                $location,
                $input,
                $envReport,
                static fn (): string => self::generateUuidV4(),
            );
            $resolvedInput = $init['input'];
            $state = $init['state'];
            $keypair = $init['keypair'];
            $activeRoots = $init['activeRoots'];

            $this->privateState->persist($location, $state);
            $this->privateState->appendDiagnosticLog($location, [
                'stage' => 'intent_saved',
                'operationId' => $state->operationId,
                'installationId' => $state->installationId,
                'attempt' => $state->attempt,
            ], $scrubber);
            $triggerFault('after_intent_saved', $state);

            // 4. Activation / Reconcile with publisher
            $currentStage = 'activation';
            $envelopeVerifier = new EnvelopeVerifier($activeRoots);
            $receiptVerifier = new ReceiptVerifier;
            $releaseVerifier = new ReleaseVerifier($envelopeVerifier);
            $deliveryVerifier = new DeliveryVerifier;

            $identity = new InstallationIdentity(
                installationId: $state->installationId,
                product: $resolvedInput->product,
                profile: $resolvedInput->profile,
                domain: $resolvedInput->domain,
            );
            $proof = new ActivationProof(
                activationKey: $resolvedInput->activationKey,
                installationId: $state->installationId,
                installPubKeyB64: $keypair['publicKeyB64'],
                installSecretKeyB64: $keypair['secretKeyB64'],
                intentHash: self::computePublisherIntentHash(
                    $state->intentHash,
                    $state->appDbIdentity,
                    $state->controlDbIdentity,
                ),
                stage1CommitToken: $resolvedInput->stage1CommitToken ?? $state->stage1CommitToken,
            );

            $activated = $this->activationFlow->activateOrReconcile(
                $location,
                $state,
                $resolvedInput,
                $identity,
                $proof,
                $envelopeVerifier,
                $receiptVerifier,
                $scrubber,
                $diagnostics,
                $triggerFault,
            );
            $state = $activated['state'];
            $verifiedReceipt = $activated['receipt'];

            // 5-9. Offline continuation vs online manifest fetch, grant, download, and staging
            $staged = $this->stepRunner->ensureVerifiedTree(
                $location,
                $state,
                $resolvedInput,
                $activeRoots,
                $identity,
                $verifiedReceipt,
                $proof,
                $envelopeVerifier,
                $releaseVerifier,
                $deliveryVerifier,
                $scrubber,
                $nowFn,
                $triggerFault,
                $currentStage,
                $attemptDir,
                $diagnostics,
            );
            $state = $staged['state'];
            $verifiedTree = $staged['tree'];

            // 10. Shared configuration & single app key ONCE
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

            $includedFilesBeforeHandoff = get_included_files();

            // 11. Handoff to Stage 1 in a separate CLI process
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
        } catch (BootstrapException|ClientException|TrustException $e) {
            if ($attemptDir !== null) {
                $this->stagingTree->cleanupAttempt($attemptDir);
            }
            $stage = ($e instanceof BootstrapException || $e instanceof ClientException) ? $e->stage : $currentStage;
            $errorCode = $e->errorCode;
            $action = ($e instanceof BootstrapException || $e instanceof ClientException) ? $e->operatorAction : 'verify_trust_and_retry';
            $cleanMessage = $scrubber->scrub($e->getMessage());

            if ($state !== null && is_dir($location->privateDir) && is_file($location->statePath())) {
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
                } catch (BootstrapException|ClientException|TrustException) {
                    // Best-effort error state recording
                }
            }

            return new SetupResult(
                ok: false,
                stage: $stage,
                errorCode: $errorCode,
                operatorAction: $action,
                message: $cleanMessage,
                operationId: $state->operationId ?? ($resolvedInput->operationId ?? ''),
                installationId: $state->installationId ?? ($resolvedInput->installationId ?? ''),
                activationId: $state->activationId ?? ($resolvedInput->activationId ?? ''),
                verifiedTreePath: $state?->verifiedTreePath,
                configPath: $state?->configDigest !== null ? $location->sharedConfigPath() : null,
                privateStatePath: is_file($location->statePath()) ? $location->statePath() : null,
                localState: $state,
                stageResult: null,
                includedFilesBeforeHandoff: $includedFilesBeforeHandoff,
                diagnostics: $diagnostics,
            );
        } finally {
            if ($lock instanceof LockHandle && $lock->isHeld()) {
                $this->releaseLock->release($lock);
            }
        }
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
