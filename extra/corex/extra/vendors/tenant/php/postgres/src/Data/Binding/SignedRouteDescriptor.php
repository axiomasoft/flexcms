<?php

declare(strict_types=1);

namespace Tenant\Postgres\Data\Binding;

use InvalidArgumentException;
use Packman\Attributes\Api;
use SensitiveParameter;
use Tenant\Postgres\Exceptions\Provisioning\TemplateIntegrityException;
use Tenant\Postgres\Internal\Binding\SignedRouteVerifier;
use Tenant\Postgres\Internal\Crypto\Base64Url;
use Tenant\Postgres\Internal\Database\PostgresRoute;

use function is_int;
use function is_string;
use function sodium_crypto_sign_detached;
use function sodium_memzero;

/**
 * Ed25519-signed route descriptor enabling zero-central-SQL runtime binding verification.
 */
#[Api(since: '1.0')]
final readonly class SignedRouteDescriptor
{
    private const string DOMAIN_PREFIX = "tenant-route-descriptor/v1\0";

    public function __construct(
        public string $resourceRef,
        public string $incarnation,
        public string $routeRevision,
        public string $recoveryGeneration,
        public string $clusterId,
        public string $host,
        public int $port,
        public string $database,
        public string $keyId,
        public string $signature,
        public ?int $expiresAt = null,
    ) {
        self::assertFields($resourceRef, $incarnation, $routeRevision, $recoveryGeneration, $clusterId, $host, $port, $database, $keyId, $expiresAt);
        if ($signature === '') {
            throw new InvalidArgumentException('Signed route descriptor field "signature" must be non-empty.');
        }
    }

    public static function sign(
        string $resourceRef,
        string $incarnation,
        string $routeRevision,
        string $recoveryGeneration,
        string $clusterId,
        string $host,
        int $port,
        string $database,
        string $keyId,
        #[SensitiveParameter]
        string $secretKeyBase64Url,
        ?int $expiresAt = null,
    ): self {
        self::assertFields($resourceRef, $incarnation, $routeRevision, $recoveryGeneration, $clusterId, $host, $port, $database, $keyId, $expiresAt);
        if ($secretKeyBase64Url === '') {
            throw new InvalidArgumentException('Signing key must be non-empty.');
        }

        try {
            $secretKey = Base64Url::decode($secretKeyBase64Url, 'Invalid Ed25519 signing key encoding.');
        } catch (TemplateIntegrityException) {
            throw new InvalidArgumentException('Invalid Ed25519 signing key encoding.');
        }

        try {
            if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
                throw new InvalidArgumentException('Invalid Ed25519 secret key length.');
            }

            $payload = self::canonicalPayload(
                $resourceRef,
                $incarnation,
                $routeRevision,
                $recoveryGeneration,
                $clusterId,
                $host,
                $port,
                $database,
                $keyId,
                $expiresAt,
            );
            $rawSignature = sodium_crypto_sign_detached(self::DOMAIN_PREFIX.$payload, $secretKey);
            $signature = Base64Url::encode($rawSignature);
        } finally {
            sodium_memzero($secretKey);
        }

        return new self(
            resourceRef: $resourceRef,
            incarnation: $incarnation,
            routeRevision: $routeRevision,
            recoveryGeneration: $recoveryGeneration,
            clusterId: $clusterId,
            host: $host,
            port: $port,
            database: $database,
            keyId: $keyId,
            signature: $signature,
            expiresAt: $expiresAt,
        );
    }

    private static function assertFields(
        string $resourceRef,
        string $incarnation,
        string $routeRevision,
        string $recoveryGeneration,
        string $clusterId,
        string $host,
        int $port,
        string $database,
        string $keyId,
        ?int $expiresAt,
    ): void {
        foreach ([
            'resourceRef' => $resourceRef,
            'incarnation' => $incarnation,
            'routeRevision' => $routeRevision,
            'recoveryGeneration' => $recoveryGeneration,
            'clusterId' => $clusterId,
            'host' => $host,
            'database' => $database,
            'keyId' => $keyId,
        ] as $field => $value) {
            if ($value === '') {
                throw new InvalidArgumentException(sprintf('Signed route descriptor field "%s" must be non-empty.', $field));
            }
        }

        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Signed route descriptor port must be between 1 and 65535.');
        }

        if ($expiresAt !== null && $expiresAt < 1) {
            throw new InvalidArgumentException('Signed route descriptor expiresAt must be a positive Unix timestamp.');
        }
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $requiredStrings = [
            'resource_ref',
            'incarnation',
            'route_revision',
            'recovery_generation',
            'cluster_id',
            'host',
            'database',
            'key_id',
            'signature',
        ];
        foreach ($requiredStrings as $key) {
            if (! is_string($data[$key] ?? null) || $data[$key] === '') {
                throw new InvalidArgumentException(sprintf('Signed route descriptor missing valid "%s".', $key));
            }
        }

        $port = $data['port'] ?? null;
        if (! is_int($port)) {
            throw new InvalidArgumentException('Signed route descriptor "port" must be an integer.');
        }

        $expiresAt = $data['expires_at'] ?? null;
        if ($expiresAt !== null && ! is_int($expiresAt)) {
            throw new InvalidArgumentException('Signed route descriptor "expires_at" must be an integer or null.');
        }

        /** @var non-empty-string $resourceRef */
        $resourceRef = $data['resource_ref'];
        /** @var non-empty-string $incarnation */
        $incarnation = $data['incarnation'];
        /** @var non-empty-string $routeRevision */
        $routeRevision = $data['route_revision'];
        /** @var non-empty-string $recoveryGeneration */
        $recoveryGeneration = $data['recovery_generation'];
        /** @var non-empty-string $clusterId */
        $clusterId = $data['cluster_id'];
        /** @var non-empty-string $host */
        $host = $data['host'];
        /** @var non-empty-string $database */
        $database = $data['database'];
        /** @var non-empty-string $keyId */
        $keyId = $data['key_id'];
        /** @var non-empty-string $signature */
        $signature = $data['signature'];

        return new self(
            resourceRef: $resourceRef,
            incarnation: $incarnation,
            routeRevision: $routeRevision,
            recoveryGeneration: $recoveryGeneration,
            clusterId: $clusterId,
            host: $host,
            port: $port,
            database: $database,
            keyId: $keyId,
            signature: $signature,
            expiresAt: $expiresAt,
        );
    }

    /** @param array<string, string> $trustedKeys */
    public function assertTrusted(array $trustedKeys, ?int $now = null, ?SignedRoutePolicy $policy = null): void
    {
        $encodedKey = $trustedKeys[$this->keyId] ?? null;
        if (! is_string($encodedKey) || $encodedKey === '') {
            throw new TemplateIntegrityException('The signed route descriptor key is not trusted.');
        }

        $publicKey = SignedRouteVerifier::decodePublicKey($encodedKey);
        SignedRouteVerifier::assertTrustedWithRawKey($this, $publicKey, $now, $policy);
    }

    /** @param array<string, mixed> $route */
    public function matchesRoute(array $route): bool
    {
        $routePort = array_key_exists('port', $route) ? $route['port'] : 5432;

        return ($route['host'] ?? null) === $this->host
            && ($route['database'] ?? null) === $this->database
            && PostgresRoute::normalizePort($routePort) === $this->port;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = [
            'cluster_id' => $this->clusterId,
            'database' => $this->database,
            'host' => $this->host,
            'incarnation' => $this->incarnation,
            'key_id' => $this->keyId,
            'port' => $this->port,
            'recovery_generation' => $this->recoveryGeneration,
            'resource_ref' => $this->resourceRef,
            'route_revision' => $this->routeRevision,
            'signature' => $this->signature,
        ];

        if ($this->expiresAt !== null) {
            $data['expires_at'] = $this->expiresAt;
        }

        return $data;
    }

    private static function canonicalPayload(
        string $resourceRef,
        string $incarnation,
        string $routeRevision,
        string $recoveryGeneration,
        string $clusterId,
        string $host,
        int $port,
        string $database,
        string $keyId,
        ?int $expiresAt,
    ): string {
        return SignedRouteVerifier::canonicalPayload(
            $resourceRef,
            $incarnation,
            $routeRevision,
            $recoveryGeneration,
            $clusterId,
            $host,
            $port,
            $database,
            $keyId,
            $expiresAt,
        );
    }
}
