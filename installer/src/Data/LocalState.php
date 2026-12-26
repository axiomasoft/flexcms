<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Bootstrap\Data;

use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\TrustException;
use stdClass;

final readonly class LocalState
{
    public const string FORMAT = 'local-state.v1';

    public const array REQUIRED_FIELDS = [
        'format',
        'installationId',
        'activationId',
        'operationId',
        'desiredRelease',
        'activeRelease',
        'intentHash',
        'receiptDigest',
        'maxSequence',
        'verified',
        'stage',
        'attempt',
        'postconditionDigest',
        'errorCode',
    ];

    public const array ALLOWED_STAGES = [
        'init',
        'intent_saved',
        'activating',
        'activated',
        'manifest_verified',
        'verified',
        'configured',
        'handed_off',
    ];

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
        public ?string $trustSetDigest = null,
        public ?string $appDbIdentity = null,
        public ?string $controlDbIdentity = null,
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
            'maxSequence' => $this->maxSequence === [] ? new stdClass : $this->maxSequence,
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
        if ($this->trustSetDigest !== null) {
            $base['trustSetDigest'] = $this->trustSetDigest;
        }
        if ($this->sequenceDigests !== []) {
            $base['sequenceDigests'] = $this->sequenceDigests;
        }
        if ($this->appDbIdentity !== null) {
            $base['appDbIdentity'] = $this->appDbIdentity;
        }
        if ($this->controlDbIdentity !== null) {
            $base['controlDbIdentity'] = $this->controlDbIdentity;
        }

        return $base;
    }

    /**
     * Strictly validates schema, required fields, JSON container types, allowed stage,
     * and internal state consistency before allowing resume.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, 'object'|'array'>  $jsonTypes
     */
    public static function fromArray(array $data, array $jsonTypes = []): self
    {
        if (($data['format'] ?? null) !== self::FORMAT) {
            throw new TrustException('invalid_local_state_format', 'private_state', 'Unsupported local-state format.', 400);
        }

        foreach (self::REQUIRED_FIELDS as $field) {
            if (! array_key_exists($field, $data)) {
                throw new TrustException(
                    'invalid_local_state',
                    'private_state',
                    "Missing required local-state field: {$field}.",
                    400,
                    ['field' => $field],
                );
            }
        }

        foreach (['installationId', 'activationId', 'operationId', 'desiredRelease'] as $reqStr) {
            if (! is_string($data[$reqStr]) || $data[$reqStr] === '') {
                throw new TrustException(
                    'invalid_local_state',
                    'private_state',
                    "Field {$reqStr} must be a non-empty string.",
                    400,
                    ['field' => $reqStr],
                );
            }
        }

        if (! is_string($data['intentHash']) || ! CanonicalJson::isLowerHex($data['intentHash'], 64)) {
            throw new TrustException('invalid_local_state', 'private_state', 'Field intentHash must be 64 lowercase hex chars.', 400);
        }

        if (! is_string($data['stage']) || ! in_array($data['stage'], self::ALLOWED_STAGES, true)) {
            throw new TrustException('invalid_local_state', 'private_state', 'Invalid or unknown local-state stage.', 400);
        }

        if (! is_int($data['attempt']) || $data['attempt'] < 1) {
            throw new TrustException('invalid_local_state', 'private_state', 'Field attempt must be a positive integer.', 400);
        }

        $activeRelease = self::requireNullableNonEmptyString($data['activeRelease'], 'activeRelease');
        $receiptDigest = self::requireNullableDigest($data['receiptDigest'], 'receiptDigest');
        $postconditionDigest = self::requireNullableDigest($data['postconditionDigest'], 'postconditionDigest');
        $errorCode = self::requireNullableNonEmptyString($data['errorCode'], 'errorCode');

        if (! is_array($data['maxSequence'])) {
            throw new TrustException('invalid_local_state', 'private_state', 'Field maxSequence must be a JSON object.', 400);
        }
        if (isset($jsonTypes['/maxSequence']) && $jsonTypes['/maxSequence'] !== 'object') {
            throw new TrustException('invalid_local_state', 'private_state', 'Field maxSequence must be a JSON object, not array.', 400);
        }
        if ($data['maxSequence'] !== [] && array_is_list($data['maxSequence'])) {
            throw new TrustException('invalid_local_state', 'private_state', 'Field maxSequence must be a JSON object.', 400);
        }
        $maxSequence = [];
        foreach ($data['maxSequence'] as $stream => $seq) {
            if (! is_string($stream) || $stream === '' || ! is_int($seq) || $seq < 1) {
                throw new TrustException('invalid_local_state', 'private_state', 'Invalid maxSequence stream or sequence number.', 400);
            }
            $maxSequence[$stream] = $seq;
        }

        $sequenceDigests = [];
        if (array_key_exists('sequenceDigests', $data) && $data['sequenceDigests'] !== null) {
            if (! is_array($data['sequenceDigests'])
                || (isset($jsonTypes['/sequenceDigests']) && $jsonTypes['/sequenceDigests'] !== 'object')
                || ($data['sequenceDigests'] !== [] && array_is_list($data['sequenceDigests']))) {
                throw new TrustException('invalid_local_state', 'private_state', 'Field sequenceDigests must be a JSON object.', 400);
            }
            foreach ($data['sequenceDigests'] as $stream => $dig) {
                if (! is_string($stream) || $stream === '' || ! is_string($dig) || ! CanonicalJson::isLowerHex($dig, 64)) {
                    throw new TrustException('invalid_local_state', 'private_state', 'Invalid sequenceDigests entry.', 400);
                }
                $sequenceDigests[$stream] = $dig;
            }
        }

        $verified = null;
        if ($data['verified'] !== null) {
            if (! is_array($data['verified'])
                || (isset($jsonTypes['/verified']) && $jsonTypes['/verified'] !== 'object')
                || array_is_list($data['verified'])) {
                throw new TrustException('invalid_local_state', 'private_state', 'Field verified must be null or a JSON object.', 400);
            }
            $v = $data['verified'];
            foreach (['releaseId', 'manifestDigest', 'artifactDigest', 'receiptDigest'] as $vf) {
                if (! array_key_exists($vf, $v) || ! is_string($v[$vf]) || $v[$vf] === '') {
                    throw new TrustException('invalid_local_state', 'private_state', "Missing or invalid verified.{$vf}.", 400);
                }
            }
            foreach (['manifestDigest', 'artifactDigest', 'receiptDigest'] as $vDig) {
                $vDigVal = $v[$vDig];
                if (! is_string($vDigVal) || ! CanonicalJson::isLowerHex($vDigVal, 64)) {
                    throw new TrustException('invalid_local_state', 'private_state', "Field verified.{$vDig} must be 64 lowercase hex chars.", 400);
                }
            }
            $verified = [
                'releaseId' => $v['releaseId'],
                'manifestDigest' => $v['manifestDigest'],
                'artifactDigest' => $v['artifactDigest'],
                'receiptDigest' => $v['receiptDigest'],
            ];

            // Consistency between verified block, receiptDigest, and postconditionDigest
            if ($receiptDigest === null || ! hash_equals($receiptDigest, $verified['receiptDigest'])) {
                throw new TrustException('invalid_local_state', 'private_state', 'verified.receiptDigest does not match state receiptDigest.', 400);
            }
            if ($postconditionDigest === null || ! hash_equals(self::computePostconditionDigest($verified), $postconditionDigest)) {
                throw new TrustException('invalid_local_state', 'private_state', 'postconditionDigest does not match verified block.', 400);
            }
        }

        $stage = $data['stage'];
        if (in_array($stage, ['activated', 'manifest_verified', 'verified', 'configured', 'handed_off'], true) && $receiptDigest === null) {
            throw new TrustException('invalid_local_state', 'private_state', "Stage '{$stage}' requires non-null receiptDigest.", 400);
        }
        if (in_array($stage, ['verified', 'configured', 'handed_off'], true) && $verified === null) {
            throw new TrustException('invalid_local_state', 'private_state', "Stage '{$stage}' requires non-null verified block.", 400);
        }

        $activationAttempted = false;
        if (array_key_exists('activationAttempted', $data)) {
            if (! is_bool($data['activationAttempted'])) {
                throw new TrustException('invalid_local_state', 'private_state', 'Field activationAttempted must be boolean.', 400);
            }
            $activationAttempted = $data['activationAttempted'];
        }

        $trustVersion = 1;
        if (array_key_exists('trustVersion', $data)) {
            if (! is_int($data['trustVersion']) || $data['trustVersion'] < 1) {
                throw new TrustException('invalid_local_state', 'private_state', 'Field trustVersion must be a positive integer.', 400);
            }
            $trustVersion = $data['trustVersion'];
        }

        return new self(
            installationId: $data['installationId'],
            activationId: $data['activationId'],
            operationId: $data['operationId'],
            desiredRelease: $data['desiredRelease'],
            activeRelease: $activeRelease,
            intentHash: $data['intentHash'],
            receiptDigest: $receiptDigest,
            maxSequence: $maxSequence,
            verified: $verified,
            stage: $stage,
            attempt: $data['attempt'],
            postconditionDigest: $postconditionDigest,
            errorCode: $errorCode,
            activationAttempted: $activationAttempted,
            installPubKey: self::requireNullableNonEmptyString($data['installPubKey'] ?? null, 'installPubKey'),
            appKeyFingerprint: self::requireNullableDigest($data['appKeyFingerprint'] ?? null, 'appKeyFingerprint'),
            configDigest: self::requireNullableDigest($data['configDigest'] ?? null, 'configDigest'),
            verifiedTreePath: self::requireNullableNonEmptyString($data['verifiedTreePath'] ?? null, 'verifiedTreePath'),
            verifiedTreeDigest: self::requireNullableDigest($data['verifiedTreeDigest'] ?? null, 'verifiedTreeDigest'),
            stage1CommitToken: self::requireNullableNonEmptyString($data['stage1CommitToken'] ?? null, 'stage1CommitToken'),
            trustVersion: $trustVersion,
            sequenceDigests: $sequenceDigests,
            trustSetDigest: self::requireNullableDigest($data['trustSetDigest'] ?? null, 'trustSetDigest'),
            appDbIdentity: self::requireNullableNonEmptyString($data['appDbIdentity'] ?? null, 'appDbIdentity'),
            controlDbIdentity: self::requireNullableNonEmptyString($data['controlDbIdentity'] ?? null, 'controlDbIdentity'),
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
        bool $keepVerifiedTreePath = true,
        ?string $verifiedTreeDigest = null,
        bool $keepVerifiedTreeDigest = true,
        ?string $stage1CommitToken = null,
        ?int $trustVersion = null,
        ?array $sequenceDigests = null,
        ?string $trustSetDigest = null,
        ?string $appDbIdentity = null,
        ?string $controlDbIdentity = null,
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
            verifiedTreePath: $keepVerifiedTreePath ? ($verifiedTreePath ?? $this->verifiedTreePath) : $verifiedTreePath,
            verifiedTreeDigest: $keepVerifiedTreeDigest ? ($verifiedTreeDigest ?? $this->verifiedTreeDigest) : $verifiedTreeDigest,
            stage1CommitToken: $stage1CommitToken ?? $this->stage1CommitToken,
            trustVersion: $trustVersion ?? $this->trustVersion,
            sequenceDigests: $sequenceDigests ?? $this->sequenceDigests,
            trustSetDigest: $trustSetDigest ?? $this->trustSetDigest,
            appDbIdentity: $appDbIdentity ?? $this->appDbIdentity,
            controlDbIdentity: $controlDbIdentity ?? $this->controlDbIdentity,
        );
    }

    /**
     * @param  array{releaseId: string, manifestDigest: string, artifactDigest: string, receiptDigest: string}  $verified
     */
    public static function computePostconditionDigest(array $verified): string
    {
        return CanonicalJson::digest($verified);
    }

    private static function requireNullableNonEmptyString(mixed $val, string $field): ?string
    {
        if ($val === null) {
            return null;
        }
        if (! is_string($val) || $val === '') {
            throw new TrustException('invalid_local_state', 'private_state', "Field {$field} must be null or a non-empty string.", 400, ['field' => $field]);
        }

        return $val;
    }

    private static function requireNullableDigest(mixed $val, string $field): ?string
    {
        if ($val === null) {
            return null;
        }
        if (! is_string($val) || ! CanonicalJson::isLowerHex($val, 64)) {
            throw new TrustException('invalid_local_state', 'private_state', "Field {$field} must be null or 64 lowercase hex chars.", 400, ['field' => $field]);
        }

        return $val;
    }
}
