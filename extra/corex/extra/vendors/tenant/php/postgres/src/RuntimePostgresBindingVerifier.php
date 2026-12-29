<?php

declare(strict_types=1);

namespace Tenant\Postgres;

use Closure;
use Illuminate\Database\Connectors\PostgresConnector;
use Override;
use Packman\Attributes\Api;
use PDO;
use PDOException;
use RuntimeException;
use Tenant\Contracts\Verification\RuntimeConnectionVerifier;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Postgres\Data\Binding\PhysicalAccess;
use Tenant\Postgres\Data\Binding\SignedRouteDescriptor;
use Tenant\Postgres\Data\Binding\SignedRoutePolicy;
use Tenant\Postgres\Exceptions\Provisioning\TemplateIntegrityException;
use Tenant\Postgres\Internal\Binding\PostgresBindingChecks;
use Tenant\Postgres\Internal\Binding\SignedRouteVerifier;
use Tenant\Postgres\Internal\Database\PostgresRoute;
use Throwable;
use WeakMap;

use function array_key_exists;
use function hash_equals;
use function is_string;
use function time;

/**
 * Runtime HTTP/worker binding verifier operating on signed route descriptors and tenant-local
 * public.tenant_binding with zero central catalog PostgreSQL queries or session advisory locks.
 */
#[Api(since: '1.0')]
final readonly class RuntimePostgresBindingVerifier implements RuntimeConnectionVerifier
{
    /**
     * @param  array<string, string>  $trustedKeys  Map of keyId => base64url Ed25519 public key.
     * @param  (Closure(array<string, mixed>): PDO)|null  $connector
     * @param  (Closure(): int)|null  $clock
     * @param  (Closure(): string)|string|null  $expectedRecoveryGeneration
     */
    public function __construct(
        private array $trustedKeys,
        private ?Closure $connector = null,
        private ?Closure $clock = null,
        private Closure|string|null $expectedRecoveryGeneration = null,
        private ?SignedRoutePolicy $policy = null,
    ) {}

    #[Override]
    public function verify(BindingVerificationInput $input): VerifiedBinding
    {
        try {
            ['route' => $route, 'signedRoute' => $signedRoute] = $this->validateInput($input);
            $ownsConnection = $this->connector === null;
            $pdo = $ownsConnection
                ? (new PostgresConnector)->connect($route)
                : ($this->connector)($route);

            try {
                if ($pdo->getAttribute(PDO::ATTR_PERSISTENT) !== false) {
                    throw new RuntimeException('Persistent PDO connections are forbidden.');
                }
                SchemaSearchPath::default()->apply($pdo);
                PostgresBindingChecks::verifyPdo(
                    $pdo,
                    $input->expected->resourceRef,
                    $input->expected->incarnation,
                    $signedRoute->recoveryGeneration,
                    expectedDatabase: $signedRoute->database,
                );
            } finally {
                if (! $ownsConnection) {
                    SchemaSearchPath::resetQuietly($pdo);
                }
                $pdo = null;
            }

            return new VerifiedBinding($input->expected, 'tenant-postgres', $signedRoute->recoveryGeneration);
        } catch (Throwable $failure) {
            throw $this->wrapFailure($failure);
        }
    }

    #[Override]
    public function verifyConnection(BindingVerificationInput $input, object $connection): VerifiedBinding
    {
        try {
            ['signedRoute' => $signedRoute] = $this->validateInput($input);

            if (! $connection instanceof PDO) {
                throw new RuntimeException('Runtime connection verifier requires a PDO connection.');
            }
            if ($connection->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
                throw new RuntimeException('Runtime connection verifier requires a PostgreSQL PDO connection.');
            }
            if ($connection->getAttribute(PDO::ATTR_PERSISTENT) !== false) {
                throw new RuntimeException('Persistent PDO connections are forbidden.');
            }

            PostgresBindingChecks::verifyPdo(
                $connection,
                $input->expected->resourceRef,
                $input->expected->incarnation,
                $signedRoute->recoveryGeneration,
                expectedDatabase: $signedRoute->database,
                checkSearchPath: true,
            );

            return new VerifiedBinding($input->expected, 'tenant-postgres', $signedRoute->recoveryGeneration);
        } catch (Throwable $failure) {
            throw $this->wrapFailure($failure);
        }
    }

    /** @return array{route: array<string, mixed>, signedRoute: SignedRouteDescriptor} */
    private function validateInput(BindingVerificationInput $input): array
    {
        if (! $input->access instanceof PhysicalAccess) {
            throw new RuntimeException('Invalid physical access.');
        }

        $signedRoute = $input->access->signedRoute;
        if (! $signedRoute instanceof SignedRouteDescriptor) {
            throw new RuntimeException('Signed route descriptor is required for runtime verification.');
        }

        $now = $this->clock !== null ? ($this->clock)() : time();
        SignedRouteVerifier::assertTrustedWithRawKey(
            $signedRoute,
            $this->decodedKey($signedRoute->keyId),
            $now,
            $this->policy,
        );

        $rawRoute = $input->access->route;
        if (! PostgresRoute::isDirect($rawRoute) || array_key_exists('server_options', $rawRoute)) {
            throw new RuntimeException('Runtime route must be direct and non-persistent without server_options.');
        }

        if ($this->policy !== null && $this->policy->minimumSslMode !== null) {
            $sslMode = isset($rawRoute['sslmode']) && is_string($rawRoute['sslmode']) ? $rawRoute['sslmode'] : null;
            if (! $this->policy->meetsMinimumSslMode($sslMode)) {
                throw new RuntimeException('Runtime route TLS sslmode does not satisfy SignedRoutePolicy.');
            }
        }

        if (! $signedRoute->matchesRoute($rawRoute)) {
            throw new RuntimeException('Signed route descriptor does not match runtime endpoint.');
        }

        $expected = $input->expected;
        if ($signedRoute->resourceRef !== $expected->resourceRef) {
            throw new RuntimeException('Signed route resource reference mismatch.');
        }
        if ($signedRoute->incarnation !== $expected->incarnation) {
            throw new RuntimeException('Stale incarnation in signed route descriptor.');
        }
        if ($signedRoute->routeRevision !== $expected->routeRevision) {
            throw new RuntimeException('Stale route revision in signed route descriptor.');
        }

        if ($this->expectedRecoveryGeneration !== null) {
            $expectedGeneration = $this->expectedRecoveryGeneration instanceof Closure
                ? ($this->expectedRecoveryGeneration)()
                : $this->expectedRecoveryGeneration;
            if ($expectedGeneration === '' || ! hash_equals($expectedGeneration, $signedRoute->recoveryGeneration)) {
                throw new RuntimeException('Recovery generation mismatch.');
            }
        }

        return [
            'route' => PostgresRoute::enforceNonPersistent([...$rawRoute, 'port' => $signedRoute->port]),
            'signedRoute' => $signedRoute,
        ];
    }

    private function decodedKey(string $keyId): string
    {
        $cache = self::keyCache();
        $keys = $cache[$this] ?? [];
        if (isset($keys[$keyId])) {
            return $keys[$keyId];
        }

        $encodedKey = $this->trustedKeys[$keyId] ?? null;
        if (! is_string($encodedKey) || $encodedKey === '') {
            throw new TemplateIntegrityException('The signed route descriptor key is not trusted.');
        }

        $decoded = SignedRouteVerifier::decodePublicKey($encodedKey);
        $keys[$keyId] = $decoded;
        $cache[$this] = $keys;

        return $decoded;
    }

    /** @return WeakMap<self, array<string, string>> */
    private static function keyCache(): WeakMap
    {
        /** @var WeakMap<self, array<string, string>>|null $cache */
        static $cache = null;
        if ($cache === null) {
            /** @var WeakMap<self, array<string, string>> $map */
            $map = new WeakMap;
            $cache = $map;
        }

        return $cache;
    }

    private function wrapFailure(Throwable $failure): BindingMismatch
    {
        if ($failure instanceof PDOException) {
            $failure = new RuntimeException('PostgreSQL runtime binding verification failed.');
        }

        return new BindingMismatch([$failure]);
    }
}
