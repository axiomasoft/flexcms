<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Entitlements;

use Closure;
use DateTimeImmutable;
use FlexCMS\Kernel\Entitlements\EntitlementDecision;
use FlexCMS\Kernel\Entitlements\TariffGatePort;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Runtime\ConnectionHygiene;
use FlexCMS\Runtime\FileSecrets;
use Illuminate\Contracts\Redis\Factory;
use RuntimeException;
use stdClass;

final readonly class RedisSignedEntitlementGate implements TariffGatePort
{
    private FileSecrets $secrets;

    private JcsCanonicalizer $canonicalizer;

    private EntitlementCacheState $state;

    /**
     * @param  list<string>|null  $allowedKeyIds  Explicit key ID allowlist; an empty array fails closed.
     * @param  list<string>  $allowedFeatures  Optional allowlist of entitlement feature/quota keys.
     * @param  list<string>  $uncachedFeatures  Feature keys that always bypass the in-instance snapshot cache.
     */
    public function __construct(
        private Factory $redis,
        private ConnectionHygiene $hygiene,
        private string $secretDir,
        private ?array $allowedKeyIds,
        private string $redisConnection = 'central',
        ?JcsCanonicalizer $jcs = null,
        private string $signaturePrefix = 'entitlement_snapshot:v1:',
        private array $allowedFeatures = [],
        private array $uncachedFeatures = [],
        private string $keyringFile = 'keys.json',
        private int $snapshotTtlSeconds = 300,
    ) {
        if (trim($this->secretDir) === '' || trim($this->redisConnection) === '') {
            throw new RuntimeException('Entitlement gate requires an explicit secret directory and Redis connection.');
        }
        $this->secrets = new FileSecrets($this->secretDir);
        $this->canonicalizer = $jcs ?? new JcsCanonicalizer;
        $this->state = new EntitlementCacheState;
    }

    public function withinRequest(Closure $work): mixed
    {
        return $work($this);
    }

    public function hasFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): bool
    {
        $snapshot = $this->load($accountId, $featureKey, $minimumEpoch);
        $features = $snapshot->features ?? null;

        return ! isset($this->state->disabled[$featureKey]) && $features instanceof stdClass && ($features->{$featureKey} ?? null) === true;
    }

    public function requireFeature(
        string $accountId,
        string $featureKey,
        bool $write = false,
        int $minimumEpoch = 1,
    ): EntitlementDecision {
        $snapshot = $this->load($accountId, $featureKey, $minimumEpoch);
        $features = $snapshot->features ?? null;
        if (isset($this->state->disabled[$featureKey]) || ! $features instanceof stdClass || ($features->{$featureKey} ?? null) !== true) {
            throw new RuntimeException('Tariff feature is disabled.');
        }

        $policyEpoch = $snapshot->policy_epoch ?? null;

        return new EntitlementDecision(is_int($policyEpoch) ? $policyEpoch : 0, false);
    }

    public function limitFor(
        string $accountId,
        string $quotaKey,
        bool $write = false,
        int $minimumEpoch = 1,
        bool $localEntityCap = false,
    ): ?string {
        $snapshot = $this->load($accountId, $quotaKey, $minimumEpoch);
        if (isset($this->state->disabled[$quotaKey])) {
            return '0';
        }
        $limits = $snapshot->limits ?? null;
        if (! $limits instanceof stdClass || ! property_exists($limits, $quotaKey)) {
            throw new RuntimeException('The entitlement snapshot omits a required quota.');
        }
        $value = $limits->{$quotaKey};
        if ($value !== null && (! is_string($value) || preg_match('/\A(?:0|[1-9][0-9]{0,63})\z/', $value) !== 1)) {
            throw new RuntimeException('The entitlement snapshot contains an invalid quota.');
        }

        return $value;
    }

    private function load(string $account, string $key, int $minimumEpoch): stdClass
    {
        if (! self::isUuid($account) || ! $this->isAllowedKey($key)) {
            throw new RuntimeException('Invalid entitlement lookup.');
        }

        $uncached = in_array($key, $this->uncachedFeatures, true);
        if (
            ! $uncached
            && $this->state->snapshot instanceof stdClass
            && ($this->state->snapshot->account_id ?? null) === $account
            && $this->state->snapshot->policy_epoch >= $minimumEpoch
            && $this->state->expires > time()
            && ($this->allowedFeatures !== [] || isset($this->state->fetchedKeys[$key]))
        ) {
            return $this->state->snapshot;
        }

        $this->hygiene->assertIdle();
        $trackedKeys = $this->allowedFeatures !== [] ? $this->allowedFeatures : [$key];
        $conn = $this->redis->connection($this->redisConnection);
        $mgetKeys = [
            'ent:snap:v1:'.$account,
            'ent:epoch:v1:'.$account,
            ...array_map(static fn (string $metric): string => 'ent:kill:v1:'.$account.':'.$metric, $trackedKeys),
        ];
        /** @var mixed $values */
        $values = $conn->command('mget', [$mgetKeys]);
        if (! is_array($values) || ! array_is_list($values) || count($values) !== 2 + count($trackedKeys)) {
            throw new RuntimeException('Entitlement authority is unavailable.');
        }
        [$json, $epoch] = $values;
        if (
            ! is_string($json)
            || strlen($json) > 1_048_576
            || ! is_string($epoch)
            || preg_match('/\A[1-9][0-9]{0,15}\z/', $epoch) !== 1
            || $this->canonicalizer->canonicalize($json, zeroFloat: true) !== $json
        ) {
            throw new RuntimeException('Entitlement snapshot is unverifiable.');
        }
        $snapshot = json_decode($json, flags: JSON_THROW_ON_ERROR);
        if (
            ! $snapshot instanceof stdClass
            || ($snapshot->schema_version ?? null) !== 1
            || ($snapshot->signing_alg ?? null) !== 'Ed25519'
            || ($snapshot->account_id ?? null) !== $account
            || ($snapshot->policy_epoch ?? null) !== (int) $epoch
            || ! ($snapshot->features ?? null) instanceof stdClass
            || ! ($snapshot->limits ?? null) instanceof stdClass
        ) {
            throw new RuntimeException('Entitlement snapshot is unverifiable.');
        }

        $this->verify($snapshot);
        $expires = $this->expiresAt($snapshot);
        if ($snapshot->policy_epoch < $minimumEpoch) {
            throw new RuntimeException('Entitlement snapshot is below the required policy epoch.');
        }
        $disabled = [];
        $fetchedKeys = [];
        foreach (array_slice($values, 2) as $index => $kill) {
            $metric = $trackedKeys[$index];
            $fetchedKeys[$metric] = true;
            if ($kill === '1') {
                $disabled[$metric] = true;
            } elseif ($kill !== null && $kill !== false) {
                throw new RuntimeException('Entitlement revocation state is unverifiable.');
            }
        }
        $this->state->snapshot = $snapshot;
        $this->state->expires = $expires;
        $this->state->disabled = $disabled;
        $this->state->fetchedKeys = $fetchedKeys;

        return $snapshot;
    }

    private function verify(stdClass $snapshot): void
    {
        if (! is_string($snapshot->key_id ?? null) || ! is_string($snapshot->signature_ed25519 ?? null)) {
            throw new RuntimeException('Entitlement signature is missing.');
        }
        if ($this->allowedKeyIds !== null && ! in_array($snapshot->key_id, $this->allowedKeyIds, true)) {
            throw new RuntimeException('Entitlement key ID is not allowed.');
        }

        $ring = json_decode($this->secrets->read($this->keyringFile), flags: JSON_THROW_ON_ERROR);
        $keysObj = $ring instanceof stdClass && ($ring->keys ?? null) instanceof stdClass ? $ring->keys : null;
        $key = $keysObj !== null ? ($keysObj->{$snapshot->key_id} ?? null) : null;
        $public = $key instanceof stdClass && is_string($key->public_key ?? null) ? base64_decode($key->public_key, true) : false;
        $signature = base64_decode($snapshot->signature_ed25519, true);
        $unsigned = clone $snapshot;
        unset($unsigned->signature_ed25519);
        $payload = $this->canonicalizer->canonicalize(json_encode($unsigned, JSON_THROW_ON_ERROR), zeroFloat: true);

        if (
            ! $key instanceof stdClass
            || ! in_array($key->status ?? null, ['active', 'verify_only'], true)
            || $public === false
            || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || $signature === false
            || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($signature, $this->signaturePrefix.$payload, $public)
        ) {
            throw new RuntimeException('Entitlement signature is unverifiable.');
        }
    }

    private function expiresAt(stdClass $snapshot): int
    {
        $issued = is_string($snapshot->issued_at ?? null) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $snapshot->issued_at) : false;
        $expires = is_string($snapshot->expires_at ?? null) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $snapshot->expires_at) : false;
        if (
            $issued === false
            || $expires === false
            || $issued->getTimestamp() > time()
            || $expires->getTimestamp() <= time()
            || $expires->getTimestamp() !== $issued->getTimestamp() + $this->snapshotTtlSeconds
        ) {
            throw new RuntimeException('Entitlement snapshot is stale.');
        }

        return $expires->getTimestamp();
    }

    private function isAllowedKey(string $key): bool
    {
        if ($this->allowedFeatures !== []) {
            return in_array($key, $this->allowedFeatures, true);
        }

        return preg_match('/\A[a-z][a-z0-9_.:-]{0,127}\z/', $key) === 1;
    }

    private static function isUuid(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $value) === 1;
    }
}
