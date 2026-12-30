<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use FlexCMS\Foundation\Settings\CascadeSettingsStore;
use FlexCMS\Foundation\Settings\Exceptions\SettingSecretDowngradeException;
use FlexCMS\Foundation\Settings\Exceptions\SettingValueTooLargeException;
use FlexCMS\Foundation\Settings\Exceptions\SettingVersionConflictException;
use FlexCMS\Foundation\Settings\SettingsSchemaRegistry;
use FlexCMS\Foundation\Settings\SettingsSecretCipher;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestEnvironment;

final class CascadeSettingsSecurityTest extends TestCase
{
    private string $schemaName = '';

    private ?Connection $connection = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schemaName = 'p05_settings_sec_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'pgsql');
        $capsule->getDatabaseManager()->setDefaultConnection('pgsql');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $app->instance('db', $capsule->getDatabaseManager());

        $conn = $capsule->getConnection('pgsql');
        $conn->statement("CREATE SCHEMA {$this->schemaName}");
        $conn->statement("SET search_path TO {$this->schemaName}");

        $create = require dirname(__DIR__, 3).'/core/foundation/database/migrations/tenant/2026_10_01_010040_create_sys_settings.php';
        self::assertIsObject($create);
        self::assertTrue(method_exists($create, 'up'));
        $create->up();

        // Insert a pre-existing violating secret+autoload row before hardening migration cleans it up.
        $conn->statement(<<<'SQL'
            INSERT INTO sys_settings (
                id, tenant_id, scope_type, scope_id, namespace, setting_key,
                value_json, is_secret, public_safe, autoload, version, updated_at
            ) VALUES (
                '01950000-0000-7000-8000-000000000999', NULL, 'global', NULL, 'legacy', 'api_key',
                '"plain-legacy"', true, false, true, 1, clock_timestamp()
            )
            SQL);

        $harden = require dirname(__DIR__, 3).'/core/foundation/database/migrations/tenant/2026_12_30_010045_harden_sys_settings.php';
        self::assertIsObject($harden);
        self::assertTrue(method_exists($harden, 'up'));
        $harden->up();

        $this->connection = $conn;
    }

    protected function tearDown(): void
    {
        if ($this->connection instanceof Connection && $this->schemaName !== '') {
            $this->connection->statement('SET search_path TO public');
            $this->connection->statement("DROP SCHEMA IF EXISTS {$this->schemaName} CASCADE");
            $this->connection->disconnect();
        }
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        parent::tearDown();
    }

    public function test_harden_migration_cleans_secret_autoload_and_supports_scope_key(): void
    {
        $conn = $this->connection;
        self::assertInstanceOf(Connection::class, $conn);

        $legacy = $conn->table('sys_settings')->where('id', '01950000-0000-7000-8000-000000000999')->first();
        self::assertNotNull($legacy);
        self::assertFalse((bool) $legacy->autoload);

        $store = new CascadeSettingsStore($conn);
        $tenantId = '01950000-0000-7000-8000-000000000010';

        // Non-UUID scope_key (e.g. plan_app / active_role) upsert via COALESCE(scope_key, '').
        $store->put('plan_app', $tenantId, null, 'ui', 'density', 'compact', publicSafe: true, scopeKey: 'pro:crm');
        $store->put('plan_app', $tenantId, null, 'ui', 'density', 'cozy', publicSafe: true, scopeKey: 'pro:crm');

        self::assertSame(
            'cozy',
            $store->get('ui', 'density', $tenantId, scopeChain: [
                ['global', null, null, null],
                ['tenant', $tenantId, null, null],
                ['plan_app', $tenantId, null, 'pro:crm'],
            ]),
        );

        // Verify timestamp includes non-zero/formatted microseconds (not literal '.u+00').
        $updatedAt = (string) $conn->table('sys_settings')
            ->where('scope_type', 'plan_app')
            ->where('scope_key', 'pro:crm')
            ->value('updated_at');
        self::assertNotSame('', $updatedAt);
        self::assertStringNotContainsString('.u', $updatedAt);
    }

    public function test_guest_on_non_public_site_override_returns_null_without_falling_back_to_global(): void
    {
        $conn = $this->connection;
        self::assertInstanceOf(Connection::class, $conn);
        $store = new CascadeSettingsStore($conn);

        $tenantId = '01950000-0000-7000-8000-000000000010';
        $siteId = '01950000-0000-7000-8000-000000000100';

        $store->put('global', null, null, 'branding', 'banner', 'public-global', publicSafe: true, autoload: true);
        $store->put('site', $tenantId, $siteId, 'branding', 'banner', 'private-site', publicSafe: false, autoload: true);

        self::assertSame('private-site', $store->get('branding', 'banner', $tenantId, $siteId, forGuest: false));
        self::assertNull($store->get('branding', 'banner', $tenantId, $siteId, forGuest: true));
        self::assertArrayNotHasKey('branding.banner', $store->publicAutoload($tenantId, $siteId));
    }

    public function test_secret_downgrade_rejected_and_xchacha20_envelope_rotation_and_aad(): void
    {
        $conn = $this->connection;
        self::assertInstanceOf(Connection::class, $conn);

        $k1 = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
        $k2 = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
        $cipher = new SettingsSecretCipher('k1', ['k1' => $k1, 'k2' => $k2]);
        $schemas = (new SettingsSchemaRegistry(['locked.mode']))
            ->defineFromSchema('payments', 'secret_key', ['x-flex-secret' => true, 'x-flex-levels' => ['tenant', 'site']]);

        $store = new CascadeSettingsStore($conn, schemas: $schemas, cipher: $cipher);
        $tenantId = '01950000-0000-7000-8000-000000000010';
        $siteId = '01950000-0000-7000-8000-000000000100';

        $store->put('site', $tenantId, $siteId, 'payments', 'secret_key', 'sk_test_123', isSecret: true);

        $raw = $conn->table('sys_settings')
            ->where('namespace', 'payments')
            ->where('setting_key', 'secret_key')
            ->value('value_json');
        self::assertIsString($raw);
        $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('xchacha20poly1305', $decoded['$enc']);
        self::assertSame('k1', $decoded['kid']);
        self::assertStringNotContainsString('sk_test_123', $raw);
        self::assertSame('sk_test_123', $store->get('payments', 'secret_key', $tenantId, $siteId));

        // Rotate k1 -> k2.
        $report = $store->rotateSecrets('k2');
        self::assertSame(2, $report['scanned']); // legacy + payments.secret_key
        self::assertSame(2, $report['rotated']);
        $rotatedRaw = $conn->table('sys_settings')
            ->where('namespace', 'payments')
            ->where('setting_key', 'secret_key')
            ->value('value_json');
        self::assertIsString($rotatedRaw);
        $rotatedDecoded = json_decode($rotatedRaw, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($rotatedDecoded);
        self::assertSame('k2', $rotatedDecoded['kid']);
        self::assertSame('sk_test_123', $store->get('payments', 'secret_key', $tenantId, $siteId));

        // AAD tamper detection.
        $badAad = SettingsSecretCipher::buildAad($tenantId, 'site', $siteId, null, 'payments', 'wrong_key');
        try {
            $cipher->decrypt($rotatedDecoded, $badAad);
            self::fail('Expected RuntimeException on tampered AAD.');
        } catch (RuntimeException) {
            // Expected.
        }

        // Downgrading is_secret MUST fail.
        try {
            $store->put('site', $tenantId, $siteId, 'payments', 'secret_key', 'plain', isSecret: false);
            self::fail('Expected SettingSecretDowngradeException.');
        } catch (SettingSecretDowngradeException) {
            // Expected.
        }

        // Writing env-locked key MUST fail.
        try {
            $store->put('global', null, null, 'locked', 'mode', 'override');
            self::fail('Expected InvalidArgumentException for env-locked key.');
        } catch (InvalidArgumentException) {
            // Expected.
        }
    }

    public function test_merged_autoload_budget_optimistic_lock_and_forget(): void
    {
        $conn = $this->connection;
        self::assertInstanceOf(Connection::class, $conn);
        $store = new CascadeSettingsStore($conn);
        $tenantId = '01950000-0000-7000-8000-000000000010';
        $siteId = '01950000-0000-7000-8000-000000000100';

        // 40 KB at global + 30 KB at site = 70 KB merged > 64 KB limit!
        $store->put('global', null, null, 'perf', 'a', str_repeat('a', 40000), publicSafe: true, autoload: true);
        try {
            $store->put('site', $tenantId, $siteId, 'perf', 'b', str_repeat('b', 30000), publicSafe: true, autoload: true);
            self::fail('Expected SettingValueTooLargeException across merged layers.');
        } catch (SettingValueTooLargeException) {
            // Expected.
        }

        // Optimistic lock + forget().
        $store->put('site', $tenantId, $siteId, 'app', 'title', 'V1');
        $store->put('site', $tenantId, $siteId, 'app', 'title', 'V2', expectedVersion: 1);
        try {
            $store->put('site', $tenantId, $siteId, 'app', 'title', 'V3', expectedVersion: 1);
            self::fail('Expected SettingVersionConflictException.');
        } catch (SettingVersionConflictException) {
            // Expected.
        }

        self::assertTrue($store->forget('site', $tenantId, $siteId, 'app', 'title', expectedVersion: 2));
        self::assertNull($store->get('app', 'title', $tenantId, $siteId));
    }
}
