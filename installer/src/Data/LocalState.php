<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap\Data;

use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\TrustException;

final readonly class LocalState
{
    public const string FORMAT = 'local-state.v1';

    /**
     * @param  array<string, int>  $maxSequence
     * @param  array<string, string>  $sequenceDigests
     * @param  array{releaseId: string, manifestDigest: string, artifactDigest: string, receiptDigest: string}|null  $verified
     */
    public function __construct(
        public string $installationId,
        public string $activationId,
        public string $operationId,
        public string $desiredRelease,
        public ?string $activeRelease,
        public string $intentHash,
        public ?string $receiptDigest,
        public array $maxSequence,
        public ?array $verified,
        public string $stage,
        public int $attempt,
        public ?string $postconditionDigest,
        public ?string $errorCode,
        public bool $activationAttempted = false,
        public ?string $installPubKey = null,
        public ?string $appKeyFingerprint = null,
        public ?string $configDigest = null,
        public ?string $verifiedTreePath = null,
        public ?string $verifiedTreeDigest = null,
        public ?string $stage1CommitToken = null,
        public int $trustVersion = 1,
        public array $sequenceDigests = [],
    ) {}

    /**
     * Canonical serialization preserving exact plan/examples/installer/install/private-state.json fields.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $base = [
            'format' => self::FORMAT,
            'installationId' => $this->installationId,
            'activationId' => $this->activationId,
            'operationId' => $this->operationId,
            'desiredRelease' => $this->desiredRelease,
            'activeRelease' => $this->activeRelease,
            'intentHash' => $this->intentHash,
            'receiptDigest' => $this->receiptDigest,
            'maxSequence' => $this->maxSequence,
            'verified' => $this->verified,
            'stage' => $this->stage,
            'attempt' => $this->attempt,
            'postconditionDigest' => $this->postconditionDigest,
            'errorCode' => $this->errorCode,
        ];

        // Additional non-secret Stage 0 / N03 recovery fields
        if ($this->activationAttempted) {
            $base['activationAttempted'] = true;
        }
        if ($this->installPubKey !== null) {
            $base['installPubKey'] = $this->installPubKey;
        }
        if ($this->appKeyFingerprint !== null) {
            $base['appKeyFingerprint'] = $this->appKeyFingerprint;
        }
        if ($this->configDigest !== null) {
            $base['configDigest'] = $this->configDigest;
        }
        if ($this->verifiedTreePath !== null) {
            $base['verifiedTreePath'] = $this->verifiedTreePath;
        }
        if ($this->verifiedTreeDigest !== null) {
            $base['verifiedTreeDigest'] = $this->verifiedTreeDigest;
        }
        if ($this->stage1CommitToken !== null) {
            $base['stage1CommitToken'] = $this->stage1CommitToken;
        }
        if ($this->trustVersion > 1) {
            $base['trustVersion'] = $this->trustVersion;
        }
        if ($this->sequenceDigests !== []) {
            $base['sequenceDigests'] = $this->sequenceDigests;
        }

        return $base;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        if (($data['format'] ?? null) !== self::FORMAT) {
            throw new TrustException('invalid_local_state_format', 'private_state', 'Unsupported local-state format.', 400);
        }

        $maxSequence = [];
        foreach ((array) ($data['maxSequence'] ?? []) as $stream => $seq) {
            $maxSequence[(string) $stream] = (int) $seq;
        }

        $sequenceDigests = [];
        foreach ((array) ($data['sequenceDigests'] ?? []) as $stream => $dig) {
            $sequenceDigests[(string) $stream] = (string) $dig;
        }

        $verified = null;
        if (is_array($data['verified'] ?? null)) {
            $v = $data['verified'];
            $verified = [
                'releaseId' => (string) ($v['releaseId'] ?? ''),
                'manifestDigest' => (string) ($v['manifestDigest'] ?? ''),
                'artifactDigest' => (string) ($v['artifactDigest'] ?? ''),
                'receiptDigest' => (string) ($v['receiptDigest'] ?? ''),
            ];
        }

        return new self(
            installationId: (string) ($data['installationId'] ?? ''),
            activationId: (string) ($data['activationId'] ?? ''),
            operationId: (string) ($data['operationId'] ?? ''),
            desiredRelease: (string) ($data['desiredRelease'] ?? ''),
            activeRelease: isset($data['activeRelease']) && is_string($data['activeRelease']) ? $data['activeRelease'] : null,
            intentHash: (string) ($data['intentHash'] ?? ''),
            receiptDigest: isset($data['receiptDigest']) && is_string($data['receiptDigest']) ? $data['receiptDigest'] : null,
            maxSequence: $maxSequence,
            verified: $verified,
            stage: (string) ($data['stage'] ?? 'init'),
            attempt: (int) ($data['attempt'] ?? 1),
            postconditionDigest: isset($data['postconditionDigest']) && is_string($data['postconditionDigest']) ? $data['postconditionDigest'] : null,
            errorCode: isset($data['errorCode']) && is_string($data['errorCode']) ? $data['errorCode'] : null,
            activationAttempted: (bool) ($data['activationAttempted'] ?? false),
            installPubKey: isset($data['installPubKey']) && is_string($data['installPubKey']) ? $data['installPubKey'] : null,
            appKeyFingerprint: isset($data['appKeyFingerprint']) && is_string($data['appKeyFingerprint']) ? $data['appKeyFingerprint'] : null,
            configDigest: isset($data['configDigest']) && is_string($data['configDigest']) ? $data['configDigest'] : null,
            verifiedTreePath: isset($data['verifiedTreePath']) && is_string($data['verifiedTreePath']) ? $data['verifiedTreePath'] : null,
            verifiedTreeDigest: isset($data['verifiedTreeDigest']) && is_string($data['verifiedTreeDigest']) ? $data['verifiedTreeDigest'] : null,
            stage1CommitToken: isset($data['stage1CommitToken']) && is_string($data['stage1CommitToken']) ? $data['stage1CommitToken'] : null,
            trustVersion: (int) ($data['trustVersion'] ?? 1),
            sequenceDigests: $sequenceDigests,
        );
    }

    /**
     * @param  array<string, int>|null  $maxSequence
     * @param  array<string, string>|null  $sequenceDigests
     * @param  array{releaseId: string, manifestDigest: string, artifactDigest: string, receiptDigest: string}|null  $verified
     */
    public function with(
        ?string $desiredRelease = null,
        ?string $activeRelease = null,
        bool $keepActiveRelease = true,
        ?string $receiptDigest = null,
        ?array $maxSequence = null,
        ?array $verified = null,
        bool $keepVerified = true,
        ?string $stage = null,
        ?int $attempt = null,
        ?string $postconditionDigest = null,
        bool $keepPostconditionDigest = true,
        ?string $errorCode = null,
        bool $clearErrorCode = false,
        ?bool $activationAttempted = null,
        ?string $installPubKey = null,
        ?string $appKeyFingerprint = null,
        ?string $configDigest = null,
        ?string $verifiedTreePath = null,
        ?string $verifiedTreeDigest = null,
        ?string $stage1CommitToken = null,
        ?int $trustVersion = null,
        ?array $sequenceDigests = null,
    ): self {
        return new self(
            installationId: $this->installationId,
            activationId: $this->activationId,
            operationId: $this->operationId,
            desiredRelease: $desiredRelease ?? $this->desiredRelease,
            activeRelease: $keepActiveRelease ? ($activeRelease ?? $this->activeRelease) : $activeRelease,
            intentHash: $this->intentHash,
            receiptDigest: $receiptDigest ?? $this->receiptDigest,
            maxSequence: $maxSequence ?? $this->maxSequence,
            verified: $keepVerified ? ($verified ?? $this->verified) : $verified,
            stage: $stage ?? $this->stage,
            attempt: $attempt ?? $this->attempt,
            postconditionDigest: $keepPostconditionDigest ? ($postconditionDigest ?? $this->postconditionDigest) : $postconditionDigest,
            errorCode: $clearErrorCode ? null : ($errorCode ?? $this->errorCode),
            activationAttempted: $activationAttempted ?? $this->activationAttempted,
            installPubKey: $installPubKey ?? $this->installPubKey,
            appKeyFingerprint: $appKeyFingerprint ?? $this->appKeyFingerprint,
            configDigest: $configDigest ?? $this->configDigest,
            verifiedTreePath: $verifiedTreePath ?? $this->verifiedTreePath,
            verifiedTreeDigest: $verifiedTreeDigest ?? $this->verifiedTreeDigest,
            stage1CommitToken: $stage1CommitToken ?? $this->stage1CommitToken,
            trustVersion: $trustVersion ?? $this->trustVersion,
            sequenceDigests: $sequenceDigests ?? $this->sequenceDigests,
        );
    }

    public static function computePostconditionDigest(array $verified): string
    {
        return CanonicalJson::digest($verified);
    }
}
