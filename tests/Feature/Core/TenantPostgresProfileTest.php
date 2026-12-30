<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use FlexCMS\Foundation\Context\TenantDatabaseProfile;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Postgres\Data\Binding\PhysicalAccess;
use Tenant\Postgres\Data\Binding\SignedRouteDescriptor;
use Tenant\Postgres\RuntimePostgresBindingVerifier;
use Tests\Support\TestEnvironment;

final class TenantPostgresProfileTest extends TestCase
{
    private string $schemaName = '';

    private ?Connection $connection = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schemaName = 'tenant_t20_'.bin2hex(random_bytes(3));

        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'pgsql');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();

        $conn = $capsule->getConnection('pgsql');
        $conn->statement("CREATE SCHEMA {$this->schemaName}");
        $this->connection = $conn;
    }

    protected function tearDown(): void
    {
        if ($this->connection instanceof Connection && $this->schemaName !== '') {
            $this->connection->statement('RESET search_path');
            $this->connection->statement("DROP SCHEMA IF EXISTS {$this->schemaName} CASCADE");
            $this->connection->disconnect();
        }
        parent::tearDown();
    }

    public function test_search_path_always_pins_pg_temp_last_and_tenancy_is_saas_only(): void
    {
        $conn = $this->connection;
        self::assertInstanceOf(Connection::class, $conn);

        $profile = new TenantDatabaseProfile;
        $path = $profile->applySearchPath($conn, $this->schemaName, ['public']);
        $schemas = $path->schemas();

        self::assertSame([$this->schemaName, 'public', 'pg_temp'], $schemas);
        self::assertSame('pg_temp', $schemas[count($schemas) - 1]);

        $row = $conn->selectOne('SHOW search_path');
        $reported = is_object($row) && isset($row->search_path) && is_string($row->search_path)
            ? $row->search_path
            : '';
        self::assertStringContainsString($this->schemaName, $reported);
        self::assertStringEndsWith('pg_temp', $reported);

        /** @var array<string, mixed> $config */
        $config = require dirname(__DIR__, 3).'/config/corex-context.php';

        self::assertFalse(TenantDatabaseProfile::shouldLoadTenancy([...$config, 'profile' => 'single_site']));
        self::assertFalse(TenantDatabaseProfile::shouldLoadTenancy([...$config, 'profile' => 'multi_site']));
        self::assertTrue(TenantDatabaseProfile::shouldLoadTenancy([...$config, 'profile' => 'saas']));

        // Verify RuntimePostgresBindingVerifier rejects connection missing/mismatched public.tenant_binding.
        $keyPair = sodium_crypto_sign_keypair();
        $secretKey = rtrim(strtr(base64_encode(sodium_crypto_sign_secretkey($keyPair)), '+/', '-_'), '=');
        $publicKey = rtrim(strtr(base64_encode(sodium_crypto_sign_publickey($keyPair)), '+/', '-_'), '=');

        $route = [
            'host' => TestEnvironment::pgHost('app'),
            'port' => TestEnvironment::pgPort('app'),
            'database' => TestEnvironment::pgDatabase('app'),
        ];
        $signed = SignedRouteDescriptor::sign(
            resourceRef: 'tenant-t20',
            incarnation: 'inc-1',
            routeRevision: 'rev-1',
            recoveryGeneration: 'gen-1',
            clusterId: 'cluster-1',
            host: $route['host'],
            port: $route['port'],
            database: $route['database'],
            keyId: 'k1',
            secretKeyBase64Url: $secretKey,
            expiresAt: time() + 300,
        );
        $verifier = new RuntimePostgresBindingVerifier(trustedKeys: ['k1' => $publicKey]);
        $input = new BindingVerificationInput(
            expected: new BindingExpectation('tenant-t20', 'inc-1', 'rev-1'),
            access: new PhysicalAccess($route, $signed),
        );

        $this->expectException(BindingMismatch::class);
        $profile->verifyConnection($verifier, $input, $conn->getPdo());
    }
}
