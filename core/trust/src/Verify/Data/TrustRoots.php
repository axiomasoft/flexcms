<?php

declare(strict_types=1);

namespace Flex\Trust\Verify\Data;

use DateTimeImmutable;
use Flex\Trust\Verify\CanonicalJson;
use Flex\Trust\Verify\TrustException;

final readonly class TrustRoots
{
    public const int EXPIRY_WARNING_DAYS = 30;

    /** @var array<string, TrustKey> */
    public array $keysByKid;

    /**
     * @param  list<TrustKey>  $keys
     * @param  list<string>  $allowedStudioIssuers
     */
    public function __construct(
        public int $version,
        public string $rootKid,
        public string $rootPublicKeyB64,
        public string $trustSetDigest,
        public array $keys,
        public bool $testOnly = false,
        public ?string $validFrom = null,
        public ?string $validUntil = null,
        public array $allowedStudioIssuers = [],
    ) {
        if ($version < 1) {
            throw new TrustException('invalid_trust_version', 'trust_roots', 'Trust root version must be >= 1.', 400);
        }
        $rawRoot = CanonicalJson::decodeBase64Strict($rootPublicKeyB64, 'rootPublicKeyB64');
        if (strlen($rawRoot) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new TrustException('invalid_public_key_length', 'trust_roots', 'Root Ed25519 public key must be 32 bytes.', 400);
        }
        if (! CanonicalJson::isLowerHex($trustSetDigest, 64)) {
            throw new TrustException('invalid_digest', 'trust_roots', 'trustSetDigest must be 64 lowercase hex chars.', 400);
        }
        $parsedFrom = $validFrom !== null ? CanonicalJson::parseRfc3339Utc($validFrom, 'validFrom') : null;
        $parsedUntil = $validUntil !== null ? CanonicalJson::parseRfc3339Utc($validUntil, 'validUntil') : null;
        if ($parsedFrom instanceof DateTimeImmutable && $parsedUntil instanceof DateTimeImmutable && $parsedFrom >= $parsedUntil) {
            throw new TrustException('invalid_trust_validity_window', 'trust_roots', 'Trust root validFrom must precede validUntil.', 400);
        }
        $byKid = [];
        foreach ($keys as $key) {
            if (isset($byKid[$key->kid])) {
                throw new TrustException('duplicate_kid', 'trust_roots', "Duplicate kid in trust set: {$key->kid}.", 400, ['kid' => $key->kid]);
            }
            $byKid[$key->kid] = $key;
        }
        $this->keysByKid = $byKid;
    }

    /**
     * @param  list<string>  $allowedStudioIssuers
     */
    public static function fromTrustSetJson(
        string $rawTrustSetJson,
        int $version,
        string $rootKid,
        string $rootPublicKeyB64,
        ?string $validFrom = null,
        ?string $validUntil = null,
        array $allowedStudioIssuers = [],
    ): self {
        $decoded = CanonicalJson::decodeStrictWithShape($rawTrustSetJson);
        $parsed = $decoded['value'];
        $types = $decoded['types'];
        if (! CanonicalJson::isJsonObject($parsed, $types, '')) {
            throw new TrustException('invalid_trust_set', 'trust_roots', 'Trust set must be a JSON object.', 400);
        }
        if (($parsed['algorithm'] ?? null) !== 'Ed25519') {
            throw new TrustException('unsupported_algorithm', 'trust_roots', 'Only Ed25519 algorithm is supported.', 400);
        }
        if (! isset($parsed['keys']) || ! CanonicalJson::isJsonList($parsed['keys'], $types, '/keys')) {
            throw new TrustException('invalid_trust_set', 'trust_roots', 'Trust set keys must be a JSON array.', 400);
        }
        $keys = [];
        foreach ($parsed['keys'] as $idx => $entry) {
            if (! CanonicalJson::isJsonObject($entry, $types, '/keys/'.$idx)) {
                throw new TrustException('invalid_trust_key', 'trust_roots', 'Each trust key must be a JSON object.', 400);
            }
            $keys[] = TrustKey::fromArray($entry);
        }

        return new self(
            version: $version,
            rootKid: $rootKid,
            rootPublicKeyB64: $rootPublicKeyB64,
            trustSetDigest: CanonicalJson::sha256($rawTrustSetJson),
            keys: $keys,
            testOnly: (bool) ($parsed['testOnly'] ?? false),
            validFrom: $validFrom,
            validUntil: $validUntil,
            allowedStudioIssuers: $allowedStudioIssuers,
        );
    }

    public function findKey(string $kid): ?TrustKey
    {
        return $this->keysByKid[$kid] ?? null;
    }

    public function validFromAt(): ?DateTimeImmutable
    {
        return $this->validFrom !== null ? CanonicalJson::parseRfc3339Utc($this->validFrom, 'validFrom') : null;
    }

    public function validUntilAt(): ?DateTimeImmutable
    {
        return $this->validUntil !== null ? CanonicalJson::parseRfc3339Utc($this->validUntil, 'validUntil') : null;
    }

    public function isNotYetValidAt(DateTimeImmutable $now): bool
    {
        $from = $this->validFromAt();

        return $from instanceof DateTimeImmutable && $now < $from;
    }

    public function isExpiredAt(DateTimeImmutable $now): bool
    {
        $until = $this->validUntilAt();

        return $until instanceof DateTimeImmutable && $now >= $until;
    }

    public function isExpiringWithin(DateTimeImmutable $now, int $days = self::EXPIRY_WARNING_DAYS): bool
    {
        $until = $this->validUntilAt();

        return $until instanceof DateTimeImmutable && $now < $until && $until <= $now->modify("+{$days} days");
    }

    public function assertValidAt(DateTimeImmutable $now): void
    {
        if ($this->isNotYetValidAt($now)) {
            throw new TrustException(
                'trust_root_not_yet_valid',
                'trust_roots',
                "Trust root '{$this->rootKid}' (v{$this->version}) is not valid until {$this->validFrom}.",
                403,
                ['rootKid' => $this->rootKid, 'version' => $this->version, 'validFrom' => $this->validFrom],
            );
        }
        if ($this->isExpiredAt($now)) {
            throw new TrustException(
                'trust_root_expired',
                'trust_roots',
                "Trust root '{$this->rootKid}' (v{$this->version}) expired at {$this->validUntil}.",
                403,
                ['rootKid' => $this->rootKid, 'version' => $this->version, 'validUntil' => $this->validUntil],
            );
        }
    }

    /** @return non-empty-string */
    public function rawRootPublicKey(): string
    {
        $raw = CanonicalJson::decodeBase64Strict($this->rootPublicKeyB64, 'rootPublicKeyB64');
        if ($raw === '' || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new TrustException('invalid_public_key_length', 'trust_roots', 'Root Ed25519 public key must be 32 bytes.', 400);
        }

        return $raw;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'version' => $this->version,
            'rootKid' => $this->rootKid,
            'rootPublicKeyB64' => $this->rootPublicKeyB64,
            'trustSetDigest' => $this->trustSetDigest,
            'testOnly' => $this->testOnly,
            'validFrom' => $this->validFrom,
            'validUntil' => $this->validUntil,
            'allowedStudioIssuers' => $this->allowedStudioIssuers,
            'keys' => array_map(static fn (TrustKey $k): array => $k->toArray(), $this->keys),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $keys = [];
        foreach ((array) ($data['keys'] ?? []) as $entry) {
            if (! is_array($entry)) {
                throw new TrustException('invalid_trust_key', 'trust_roots', 'Invalid key entry.', 400);
            }
            $keys[] = TrustKey::fromArray($entry);
        }

        return new self(
            version: (int) ($data['version'] ?? 0),
            rootKid: (string) ($data['rootKid'] ?? ''),
            rootPublicKeyB64: (string) ($data['rootPublicKeyB64'] ?? ''),
            trustSetDigest: (string) ($data['trustSetDigest'] ?? ''),
            keys: $keys,
            testOnly: (bool) ($data['testOnly'] ?? false),
            validFrom: isset($data['validFrom']) && is_string($data['validFrom']) ? $data['validFrom'] : null,
            validUntil: isset($data['validUntil']) && is_string($data['validUntil']) ? $data['validUntil'] : null,
            allowedStudioIssuers: array_values(array_map(strval(...), (array) ($data['allowedStudioIssuers'] ?? []))),
        );
    }
}
