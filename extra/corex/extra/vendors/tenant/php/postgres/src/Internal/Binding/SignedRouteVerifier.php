<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Binding;

use Packman\Attributes\Internal;
use Tenant\Postgres\Data\Binding\SignedRouteDescriptor;
use Tenant\Postgres\Data\Binding\SignedRoutePolicy;
use Tenant\Postgres\Exceptions\Provisioning\TemplateIntegrityException;
use Tenant\Postgres\Internal\Crypto\Base64Url;

use function json_encode;
use function ksort;
use function sodium_crypto_sign_verify_detached;
use function strlen;
use function time;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const SODIUM_CRYPTO_SIGN_BYTES;
use const SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES;
use const SORT_STRING;

/**
 * Shared Ed25519 verification logic for SignedRouteDescriptor supporting cached raw 32-byte public keys.
 *
 * @internal
 */
#[Internal]
final class SignedRouteVerifier
{
    public const string DOMAIN_PREFIX = "tenant-route-descriptor/v1\0";

    public static function decodePublicKey(string $encodedKey): string
    {
        $publicKey = Base64Url::decode($encodedKey, 'Invalid base64url encoding in signed route descriptor.');
        if (strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new TemplateIntegrityException('The signed route descriptor has malformed cryptographic bytes.');
        }

        return $publicKey;
    }

    public static function assertTrustedWithRawKey(
        SignedRouteDescriptor $descriptor,
        string $publicKey,
        ?int $now = null,
        ?SignedRoutePolicy $policy = null,
    ): void {
        $signature = Base64Url::decode($descriptor->signature, 'Invalid base64url encoding in signed route descriptor.');
        if (strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new TemplateIntegrityException('The signed route descriptor has malformed cryptographic bytes.');
        }

        $payload = self::canonicalPayload(
            $descriptor->resourceRef,
            $descriptor->incarnation,
            $descriptor->routeRevision,
            $descriptor->recoveryGeneration,
            $descriptor->clusterId,
            $descriptor->host,
            $descriptor->port,
            $descriptor->database,
            $descriptor->keyId,
            $descriptor->expiresAt,
        );

        if (! sodium_crypto_sign_verify_detached($signature, self::DOMAIN_PREFIX.$payload, $publicKey)) {
            throw new TemplateIntegrityException('The signed route descriptor signature is invalid.');
        }

        if ($policy !== null && $policy->requireExpiration && $descriptor->expiresAt === null) {
            throw new TemplateIntegrityException('The signed route descriptor requires an expiration timestamp.');
        }

        $currentTime = $now ?? time();
        $clockSkew = $policy->clockSkewSeconds ?? 0;
        if ($descriptor->expiresAt !== null && $descriptor->expiresAt < ($currentTime - $clockSkew)) {
            throw new TemplateIntegrityException('The signed route descriptor has expired.');
        }
    }

    public static function canonicalPayload(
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
        $fields = [
            'cluster_id' => $clusterId,
            'database' => $database,
            'host' => $host,
            'incarnation' => $incarnation,
            'key_id' => $keyId,
            'port' => $port,
            'recovery_generation' => $recoveryGeneration,
            'resource_ref' => $resourceRef,
            'route_revision' => $routeRevision,
        ];

        if ($expiresAt !== null) {
            $fields['expires_at'] = $expiresAt;
        }

        ksort($fields, SORT_STRING);

        return json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
