<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Database;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\PostgresConnector;
use Packman\Attributes\Internal;
use PDO;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Configuration\TenantOptions;
use Tenant\Laravel\Data\ResourceDescriptor;
use Tenant\Laravel\Internal\Configuration\FrameworkConfig;
use Tenant\Laravel\Internal\Runtime\LaravelRuntimeFactory;
use Tenant\Runtime\SafeTenantRuntime;
use Throwable;

/** @internal Builds guarded PostgreSQL connections verified against the active resource descriptor. */
#[Internal]
final readonly class GuardedPostgresDriver
{
    public function __construct(
        private Container $app,
        private SafeTenantRuntime $owner,
        private TenantOptions $options,
    ) {}

    /** @param array<mixed> $config */
    public function make(array $config, string $name): Connection
    {
        $guard = $this->owner->guard();
        $config = FrameworkConfig::asMap($config);
        $config['driver'] = 'pgsql';
        $config['name'] = $name;

        $database = $config['database'] ?? null;
        $prefix = $config['prefix'] ?? '';
        if (! is_string($database) || ! is_string($prefix)) {
            throw new TenantFailure('facility_configuration');
        }

        $pdoOptions = DatabaseRoutePolicy::nonPersistentPdoOptions($config['options'] ?? null);
        $effectiveConfig = $config;
        $effectiveConfig['options'] = $pdoOptions;

        $generation = $this->owner->generation();
        $connector = fn (): PDO => $this->connect($effectiveConfig);
        GuardedConnection::registerTrustedHandle($connector, $this->owner, $generation);

        return new GuardedConnection(
            $connector,
            $database,
            $prefix,
            $effectiveConfig,
            $guard,
            $this->owner,
            $generation,
        );
    }

    /** @param array<string, mixed> $effectiveConfig */
    private function connect(array $effectiveConfig): PDO
    {
        DatabaseRoutePolicy::assertNoForbiddenConnectionKeys($effectiveConfig);
        DatabaseRoutePolicy::assertSafeConfigValues($effectiveConfig, asTenantFailure: true);

        $descriptor = LaravelRuntimeFactory::descriptor($this->app);
        if (! $descriptor instanceof ResourceDescriptor) {
            throw new TenantFailure('unsupported_capability');
        }

        DatabaseRoutePolicy::assertConnectionMatchesDescriptor($effectiveConfig, $descriptor);

        $expected = $this->owner->current()->context->binding ?? throw new TenantFailure('missing');
        $verifier = LaravelRuntimeFactory::connectionVerifier($this->app);
        $input = new BindingVerificationInput($expected, $descriptor);
        $port = DatabaseRoutePolicy::validatePort(array_key_exists('port', $effectiveConfig) ? $effectiveConfig['port'] : 5432);

        $connector = $this->app->bound(PostgresConnector::class)
            ? FrameworkConfig::service($this->app, PostgresConnector::class, PostgresConnector::class)
            : new PostgresConnector;

        $pdo = $connector->connect([
            ...$effectiveConfig,
            'port' => $port,
            'search_path' => $this->options->effectiveDatabaseSearchPath(),
        ]);

        try {
            if ($pdo->getAttribute(PDO::ATTR_PERSISTENT) !== false
                || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
                throw new TenantFailure('facility_configuration');
            }
            $verifier->verifyConnection($input, $pdo);
            GuardedConnection::registerTrustedHandle($pdo, $this->owner, $this->owner->generation());
        } catch (Throwable $failure) {
            $pdo = null;
            throw $failure;
        }

        return $pdo;
    }
}
