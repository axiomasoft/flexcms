<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Tenancy;

use Closure;
use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Runtime\PostgresIdentity;
use Illuminate\Database\Connectors\PostgresConnector;
use InvalidArgumentException;
use PDO;
use Pdo\Pgsql;
use Tenant\Contracts\Context\FacetAccess;
use Tenant\Contracts\Verification\FacetAccessFactory;
use Tenant\Contracts\Verification\RuntimeConnectionVerifier;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;
use Throwable;

final readonly class TenantBindingAdapter implements FacetAccessFactory, RuntimeConnectionVerifier
{
    private const string DOMAIN = "tenant-route-descriptor/v1\0";

    /**
     * @param  array<string, string>  $trustedKeys  Ed25519 public keys, indexed by key ID
     * @param  (Closure(array<string, mixed>): PDO)|null  $connect
     * @param  (Closure(): int)|null  $unixSeconds
     */
    public function __construct(
        private array $trustedKeys,
        private ?Closure $connect = null,
        private ?Closure $unixSeconds = null,
    ) {}

    public function fromRoute(array $route, array $options = []): FacetAccess
    {
        return new PostgresBindingAccess($route, $options);
    }

    public function verify(BindingVerificationInput $input): VerifiedBinding
    {
        $access = $this->validatedAccess($input);
        try {
            $pdo = $this->connect === null
                ? (new PostgresConnector)->connect($access->route)
                : ($this->connect)($access->route);
        } catch (Throwable) {
            throw new BindingMismatch;
        }

        return $this->verifyMarker($input, $access, $pdo);
    }

    public function verifyConnection(BindingVerificationInput $input, object $connection): VerifiedBinding
    {
        if (! $connection instanceof PDO) {
            throw new BindingMismatch;
        }

        return $this->verifyMarker($input, $this->validatedAccess($input), $connection);
    }

    private function validatedAccess(BindingVerificationInput $input): PostgresBindingAccess
    {
        $access = $input->access;
        if (! $access instanceof PostgresBindingAccess) {
            throw new BindingMismatch;
        }
        $signed = $access->options['signed_route'] ?? null;
        if (! is_array($signed)) {
            throw new BindingMismatch;
        }
        $required = ['resource_ref', 'incarnation', 'route_revision', 'recovery_generation', 'cluster_id', 'host',
            'port', 'database', 'key_id', 'signature'];
        if (array_diff($required, array_keys($signed)) !== []
            || array_diff(array_keys($signed), [...$required, 'expires_at']) !== []) {
            throw new BindingMismatch;
        }
        foreach (array_diff($required, ['port']) as $field) {
            if (! is_string($signed[$field]) || $signed[$field] === '' || strlen($signed[$field]) > 256
                || preg_match('/[\x00-\x1f\x7f]/', $signed[$field]) === 1) {
                throw new BindingMismatch;
            }
        }
        $nowSec = $this->unixSeconds !== null ? ($this->unixSeconds)() : time();
        $expiry = $signed['expires_at'] ?? null;
        if (! is_int($signed['port']) || $signed['port'] < 1 || $signed['port'] > 65535
            || (array_key_exists('expires_at', $signed) && (! is_int($expiry) || $expiry <= $nowSec))) {
            throw new BindingMismatch;
        }
        /** @var array<string, mixed> $signed */
        $this->assertSignature($signed);
        if ($signed['resource_ref'] !== $input->expected->resourceRef
            || $signed['incarnation'] !== $input->expected->incarnation
            || ! UuidV7::isValid($signed['incarnation'])) {
            throw new StaleIncarnation;
        }
        if ($signed['route_revision'] !== $input->expected->routeRevision) {
            throw new StaleRoute;
        }
        RecoveryGenerationFence::assertMatches($access->options['recovery_generation'] ?? null, $signed['recovery_generation']);

        $route = $access->route;
        $port = $route['port'] ?? 5432;
        $pdoOptions = $route['options'] ?? [];
        $requiredOptions = [
            Pgsql::ATTR_DISABLE_PREPARES => true,
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
        $allowedOptionalOptions = [
            PDO::ATTR_TIMEOUT => static fn (mixed $v): bool => is_int($v) && $v >= 1 && $v <= 60,
            PDO::ATTR_ERRMODE => static fn (mixed $v): bool => $v === PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => static fn (mixed $v): bool => in_array($v, [PDO::FETCH_ASSOC, PDO::FETCH_OBJ], true),
            PDO::ATTR_STRINGIFY_FETCHES => static fn (mixed $v): bool => $v === false,
        ];
        $routeKeys = ['driver', 'host', 'port', 'database', 'username', 'password', 'sslmode',
            'sslcert', 'sslkey', 'sslrootcert', 'options'];
        if (array_diff(array_keys($route), $routeKeys) !== [] || array_key_exists('options', $access->options)
            || ($route['driver'] ?? null) !== 'pgsql'
            || ! is_string($signed['host'] ?? null) || ! is_string($signed['database'] ?? null)
            || preg_match('/\A[A-Za-z0-9._:\/\[\]-]+\z/', $signed['host']) !== 1
            || preg_match('/\A[A-Za-z0-9_.-]+\z/', $signed['database']) !== 1
            || $signed['host'] !== ($route['host'] ?? null) || $signed['database'] !== ($route['database'] ?? null)
            || (string) $signed['port'] !== (is_int($port) || is_string($port) ? (string) $port : null)
            || ! is_string($route['username'] ?? null) || ! is_string($route['password'] ?? null)
            || $route['username'] === '' || $route['password'] === ''
            || ! is_array($pdoOptions)) {
            throw new BindingMismatch;
        }
        foreach ($requiredOptions as $key => $expectedVal) {
            if (($pdoOptions[$key] ?? null) !== $expectedVal) {
                throw new BindingMismatch;
            }
        }
        foreach ($pdoOptions as $key => $val) {
            if (array_key_exists($key, $requiredOptions)) {
                continue;
            }
            $validator = $allowedOptionalOptions[$key] ?? null;
            if ($validator === null || ! $validator($val)) {
                throw new BindingMismatch;
            }
        }

        return $access;
    }

    /** @param array<string, mixed> $signed */
    private function assertSignature(array $signed): void
    {
        $key = self::decode($this->trustedKeys[$signed['key_id']] ?? '');
        $signature = self::decode($signed['signature']);
        unset($signed['signature']);

        try {
            $json = (new JcsCanonicalizer)->canonicalize(json_encode($signed, JSON_THROW_ON_ERROR), zeroFloat: true);
        } catch (Throwable) {
            throw new BindingMismatch;
        }
        if (strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($signature, self::DOMAIN.$json, $key)) {
            throw new BindingMismatch;
        }
    }

    private static function decode(mixed $encoded): string
    {
        if (! is_string($encoded) || preg_match('/\A[A-Za-z0-9_-]+\z/', $encoded) !== 1) {
            return '';
        }

        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);

        return $decoded !== false ? $decoded : '';
    }

    private function verifyMarker(BindingVerificationInput $input, PostgresBindingAccess $access, PDO $pdo): VerifiedBinding
    {
        $expiry = $access->options['signed_route']['expires_at'] ?? null;

        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || $pdo->getAttribute(PDO::ATTR_PERSISTENT) !== false
                || $pdo->inTransaction()) {
                throw new InvalidArgumentException;
            }
            PostgresIdentity::verify($pdo, $access->route['database'], $access->route['username'], restricted: true);
            $statement = $pdo->prepare(<<<'SQL'
                SELECT recovery_generation,
                       FLOOR(EXTRACT(EPOCH FROM pg_catalog.clock_timestamp()))::bigint AS pg_now_sec
                  FROM public.tenant_binding
                 WHERE singleton AND protocol = 'tenant.binding/1' AND owner_id = 'tenant-postgres'
                   AND resource_ref = ? AND incarnation = ?
                   AND pg_catalog.current_database() = ? AND session_user = ? AND current_user = session_user
                SQL);
            if ($statement === false || ! $statement->execute([
                $input->expected->resourceRef, $input->expected->incarnation, $access->route['database'], $access->route['username'],
            ])
                || ! is_array($row = $statement->fetch(PDO::FETCH_ASSOC)) || $statement->fetch(PDO::FETCH_ASSOC) !== false) {
                throw new InvalidArgumentException;
            }
            if (is_int($expiry)) {
                $rawPgNow = $row['pg_now_sec'] ?? null;
                if (! is_int($rawPgNow) && (! is_string($rawPgNow) || preg_match('/\A-?[0-9]+\z/', $rawPgNow) !== 1)) {
                    throw new InvalidArgumentException;
                }
            }
        } catch (Throwable) {
            throw new BindingMismatch;
        }

        if (is_int($expiry) && $expiry <= (int) $row['pg_now_sec']) {
            throw new StaleRoute;
        }

        $generation = $access->options['recovery_generation'];
        RecoveryGenerationFence::assertMatches($generation, $row['recovery_generation'] ?? null);

        return new VerifiedBinding($input->expected, 'tenant-postgres', $generation);
    }
}
