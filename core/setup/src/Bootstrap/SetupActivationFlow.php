<?php

declare(strict_types=1);

namespace Flex\Setup\Bootstrap;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Bootstrapper\BootstrapException;
use Flex\Bootstrapper\Data\SetupInput;
use Flex\Bootstrapper\HttpTransport;
use Flex\Trust\Clients\ActivationClient;
use Flex\Trust\Clients\ApplyReceipt;
use Flex\Trust\Clients\Data\ActivationProof;
use Flex\Trust\Clients\Data\ActivationRequest;
use Flex\Trust\Clients\Data\InstallLocation;
use Flex\Trust\Clients\Data\LocalState;
use Flex\Trust\Clients\Data\SignedEnvelope;
use Flex\Trust\Clients\PrivateState;
use Flex\Trust\Clients\SecretScrubber;
use Flex\Trust\Verify\CanonicalJson;
use Flex\Trust\Verify\Data\InstallationIdentity;
use Flex\Trust\Verify\Data\ReleaseExpectation;
use Flex\Trust\Verify\Data\SequenceFloor;
use Flex\Trust\Verify\Data\TrustKey;
use Flex\Trust\Verify\Data\TrustRoots;
use Flex\Trust\Verify\Data\VerificationPurpose;
use Flex\Trust\Verify\Data\VerifiedManifest;
use Flex\Trust\Verify\Data\VerifiedReceipt;
use Flex\Trust\Verify\EnvelopeVerifier;
use Flex\Trust\Verify\ReceiptVerifier;
use Flex\Trust\Verify\ReleaseVerifier;
use Flex\Trust\Verify\SequenceGuard;
use Flex\Trust\Verify\TrustException;

/**
 * Handles trust-root resolution, publisher activation/reconciliation, receipt sequence floors,
 * and release manifest verification with zero external dependencies.
 */
final readonly class SetupActivationFlow
{
    public function __construct(
        private TrustRoots $trustRoots,
        private PrivateState $privateState,
        private HttpTransport $transport,
        private SequenceGuard $sequenceGuard,
        private ApplyReceipt $applyReceipt,
    ) {}

    public function resolveActiveTrustRoots(InstallLocation $location, ?LocalState $existing): TrustRoots
    {
        $persisted = $this->privateState->loadTrustRoots($location);
        if ($persisted instanceof TrustRoots) {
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

        if ($existing instanceof LocalState) {
            if ($existing->trustVersion > $this->trustRoots->version && ! $persisted instanceof TrustRoots) {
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
     * @param  array<string, int>  $diagnostics
     * @param  callable(string, ?LocalState): void  $triggerFault
     * @return array{state: LocalState, receipt: VerifiedReceipt}
     */
    public function activateOrReconcile(
        InstallLocation $location,
        LocalState $state,
        SetupInput $resolvedInput,
        InstallationIdentity $identity,
        ActivationProof $proof,
        EnvelopeVerifier $envelopeVerifier,
        ReceiptVerifier $receiptVerifier,
        SecretScrubber $scrubber,
        array &$diagnostics,
        callable $triggerFault,
        ?DateTimeImmutable $now = null,
    ): array {
        $effectiveNow = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $activationClient = new ActivationClient($resolvedInput->issuerBaseUrl, $this->transport);
        $cachedReceiptBytes = $state->receiptDigest !== null
            ? $this->privateState->loadVerifiedArtifact($location, 'receipt.json')
            : null;

        if ($cachedReceiptBytes !== null && hash_equals($state->receiptDigest, CanonicalJson::sha256($cachedReceiptBytes))) {
            $payload = $envelopeVerifier->verify($cachedReceiptBytes, VerificationPurpose::Entitlement, $effectiveNow, allowExpiredRoot: true);
            $verifiedReceipt = $receiptVerifier->verify($payload, $identity);

            $entStream = "entitlement:{$verifiedReceipt->issuer}:{$verifiedReceipt->installationId}";
            $existingFloor = $this->resolveSequenceFloor($state, $entStream);
            $this->applyReceipt->handle($verifiedReceipt, $existingFloor);

            if ($state->stage1CommitToken !== null) {
                $diagnostics['lookupCalls']++;
                $lookup = $activationClient->lookup($state->activationId, $proof, $resolvedInput->domain);
                if (! $lookup->found || ! $lookup->envelope instanceof SignedEnvelope) {
                    throw new BootstrapException(
                        'activation',
                        'activation_reconcile_missing',
                        'Previously activated installation was not found during post-Stage-1 reconciliation.',
                        'inspect_publisher_state',
                    );
                }
                $isSameInstalledReceipt = hash_equals($state->receiptDigest, CanonicalJson::sha256($lookup->envelope->rawBytes));
                $freshPayload = $envelopeVerifier->verify($lookup->envelope->rawBytes, VerificationPurpose::Entitlement, $effectiveNow, allowExpiredRoot: $isSameInstalledReceipt);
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

            return ['state' => $state, 'receipt' => $verifiedReceipt];
        }

        $receiptEnvelopeBytes = null;
        if ($state->activationAttempted) {
            $diagnostics['lookupCalls']++;
            $lookup = $activationClient->lookup($state->activationId, $proof, $resolvedInput->domain);
            if ($lookup->found && $lookup->envelope instanceof SignedEnvelope) {
                $receiptEnvelopeBytes = $lookup->envelope->rawBytes;
            }
        }

        if ($receiptEnvelopeBytes === null) {
            $state = $state->with(stage: 'activating', activationAttempted: true);
            $this->privateState->persist($location, $state);
            $triggerFault('before_activation_post', $state);

            $diagnostics['activationCalls']++;
            $publisherIntentHash = Setup::computePublisherIntentHash(
                $state->intentHash,
                $state->appDbIdentity,
                $state->controlDbIdentity,
            );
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

        $payload = $envelopeVerifier->verify($receiptEnvelopeBytes, VerificationPurpose::Entitlement, $effectiveNow, allowExpiredRoot: false);
        $verifiedReceipt = $receiptVerifier->verify($payload, $identity);

        $entStream = "entitlement:{$verifiedReceipt->issuer}:{$verifiedReceipt->installationId}";
        $existingFloor = $this->resolveSequenceFloor($state, $entStream);
        $receiptDecision = $this->applyReceipt->handle($verifiedReceipt, $existingFloor);

        $maxSeq = $state->maxSequence;
        $seqDig = $state->sequenceDigests;
        $maxSeq[$entStream] = $receiptDecision->floor->maxSequence;
        $seqDig[$entStream] = $receiptDecision->floor->lastDigest;

        $this->privateState->persistVerifiedArtifact($location, 'receipt.json', $receiptEnvelopeBytes);
        $state = $state->with(
            receiptDigest: $verifiedReceipt->envelopeDigest,
            maxSequence: $maxSeq,
            stage: 'activated',
            activationAttempted: true,
            sequenceDigests: $seqDig,
        );
        $this->privateState->persist($location, $state);
        $this->privateState->appendDiagnosticLog($location, [
            'stage' => 'activated',
            'operationId' => $state->operationId,
            'receiptId' => $verifiedReceipt->receiptId,
            'sequence' => $verifiedReceipt->sequence,
        ], $scrubber);
        $triggerFault('after_activated', $state);

        return ['state' => $state, 'receipt' => $verifiedReceipt];
    }

    /**
     * Resolves a SequenceFloor for a stream, halting on history gaps where maxSequence exists without digest evidence.
     */
    public function resolveSequenceFloor(LocalState $state, string $stream): ?SequenceFloor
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
    public function advanceReleaseFloors(LocalState $state, VerifiedManifest $manifest): array
    {
        $maxSeq = $state->maxSequence;
        $seqDig = $state->sequenceDigests;

        if ($manifest->isStudio && $manifest->baseManifest instanceof VerifiedManifest) {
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
    public function verifyManifestBytes(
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
    ): VerifiedManifest {
        $manifestMeta = CanonicalJson::decodeStrict($manifestRaw);
        $manifestKid = is_array($manifestMeta) && is_string($manifestMeta['kid'] ?? null) ? $manifestMeta['kid'] : '';
        $manifestKey = $activeRoots->findKey($manifestKid);
        $manifestPurpose = ($manifestKey instanceof TrustKey && $manifestKey->role === 'studio_release')
            ? VerificationPurpose::StudioRelease
            : VerificationPurpose::Release;

        $manifestPayload = $envelopeVerifier->verify($manifestRaw, $manifestPurpose, $now, allowExpiredRoot: $offlineLocalCopy);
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
}
