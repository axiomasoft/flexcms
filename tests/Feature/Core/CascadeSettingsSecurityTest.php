<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use Flex\Foundation\Config\Laravel\ConfigRegistrar;
use Flex\Foundation\Settings\CascadeSettingsStore;
use Flex\Foundation\Settings\Console\RotateSettingsSecretsCommand;
use Flex\Foundation\Settings\Exceptions\SettingSecretDowngradeException;
use Flex\Foundation\Settings\Exceptions\SettingValueTooLargeException;
use Flex\Foundation\Settings\Exceptions\SettingVersionConflictException;
use Flex\Foundation\Settings\Laravel\SettingsRegistrar;
use Flex\Foundation\Settings\SettingsSchemaRegistry;
use Flex\Foundation\Settings\SettingsScope;
use Flex\Foundation\Settings\SettingsSecretCipher;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Console\Application as ArtisanApplication;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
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

    private ?DatabaseManager $dbManager = null;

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

        $this->dbManager = $capsule->getDatabaseManager();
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
        $store->put(new SettingsScope('plan_app', $tenantId, null, 'pro:crm'), 'ui', 'density', 'compact', publicSafe: true);
        $store->put(new SettingsScope('plan_app', $tenantId, null, 'pro:crm'), 'ui', 'density', 'cozy', publicSafe: true);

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

        $store->put(SettingsScope::global(), 'branding', 'banner', 'public-global', publicSafe: true, autoload: true);
        $store->put(SettingsScope::site($tenantId, $siteId), 'branding', 'banner', 'private-site', publicSafe: false, autoload: true);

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

        $store->put(SettingsScope::site($tenantId, $siteId), 'payments', 'secret_key', 'sk_test_123', isSecret: true);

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
            $store->put(SettingsScope::site($tenantId, $siteId), 'payments', 'secret_key', 'plain', isSecret: false);
            self::fail('Expected SettingSecretDowngradeException.');
        } catch (SettingSecretDowngradeException) {
            // Expected.
        }

        // Writing env-locked key MUST fail.
        try {
            $store->put(SettingsScope::global(), 'locked', 'mode', 'override');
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
        $store->put(SettingsScope::global(), 'perf', 'a', str_repeat('a', 40000), publicSafe: true, autoload: true);
        try {
            $store->put(SettingsScope::site($tenantId, $siteId), 'perf', 'b', str_repeat('b', 30000), publicSafe: true, autoload: true);
            self::fail('Expected SettingValueTooLargeException across merged layers.');
        } catch (SettingValueTooLargeException) {
            // Expected.
        }

        // Optimistic lock + forget().
        $store->put(SettingsScope::site($tenantId, $siteId), 'app', 'title', 'V1');
        $store->put(SettingsScope::site($tenantId, $siteId), 'app', 'title', 'V2', expectedVersion: 1);
        try {
            $store->put(SettingsScope::site($tenantId, $siteId), 'app', 'title', 'V3', expectedVersion: 1);
            self::fail('Expected SettingVersionConflictException.');
        } catch (SettingVersionConflictException) {
            // Expected.
        }

        self::assertTrue($store->forget('site', $tenantId, $siteId, 'app', 'title', expectedVersion: 2));
        self::assertNull($store->get('app', 'title', $tenantId, $siteId));
    }

    public function test_non_autoload_site_override_shadows_global_autoload_without_guest_leak(): void
    {
        $conn = $this->connection;
        self::assertInstanceOf(Connection::class, $conn);
        $store = new CascadeSettingsStore($conn);

        $tenantId = '01950000-0000-7000-8000-000000000010';
        $siteId = '01950000-0000-7000-8000-000000000100';

        $store->put(SettingsScope::global(), 'branding', 'banner', 'public-global', publicSafe: true, autoload: true);
        $store->put(SettingsScope::global(), 'branding', 'footer', 'public-footer', publicSafe: true, autoload: true);
        $store->put(SettingsScope::site($tenantId, $siteId), 'branding', 'banner', 'private-site', publicSafe: false, autoload: false);

        self::assertSame('private-site', $store->get('branding', 'banner', $tenantId, $siteId, forGuest: false));
        self::assertNull($store->get('branding', 'banner', $tenantId, $siteId, forGuest: true));

        $publicAutoload = $store->publicAutoload($tenantId, $siteId);
        self::assertArrayNotHasKey('branding.banner', $publicAutoload);
        self::assertSame('public-footer', $publicAutoload['branding.footer'] ?? null);

        $privateAutoload = $store->autoload($tenantId, $siteId, guestOnly: false);
        self::assertArrayNotHasKey('branding.banner', $privateAutoload);
        self::assertSame('public-footer', $privateAutoload['branding.footer'] ?? null);

        // 3-level re-enable: global (autoload=true) -> tenant (autoload=false) -> site (autoload=true).
        $store->put(SettingsScope::global(), 'branding', 'badge', 'global-badge', publicSafe: true, autoload: true);
        $store->put(SettingsScope::tenant($tenantId), 'branding', 'badge', 'tenant-hidden', publicSafe: false, autoload: false);
        self::assertArrayNotHasKey('branding.badge', $store->publicAutoload($tenantId));
        self::assertArrayNotHasKey('branding.badge', $store->autoload($tenantId, guestOnly: false));

        $store->put(SettingsScope::site($tenantId, $siteId), 'branding', 'badge', 'site-badge', publicSafe: true, autoload: true);
        self::assertSame('site-badge', $store->publicAutoload($tenantId, $siteId)['branding.badge'] ?? null);
    }

    public function test_optimistic_locking_uses_row_locks_and_version_guards_in_put_and_forget(): void
    {
        $conn = $this->connection;
        self::assertInstanceOf(Connection::class, $conn);
        $store = new CascadeSettingsStore($conn);

        $tenantId = '01950000-0000-7000-8000-000000000010';
        $siteId = '01950000-0000-7000-8000-000000000100';

        $store->put(SettingsScope::site($tenantId, $siteId), 'app', 'title', 'V1');

        $conn->flushQueryLog();
        $conn->enableQueryLog();
        try {
            $store->put(SettingsScope::site($tenantId, $siteId), 'app', 'title', 'V2', expectedVersion: 1);
            $putLog = array_map(
                static fn (array $entry): string => strtolower($entry['query']),
                $conn->getQueryLog(),
            );
            $putSql = implode("\n", $putLog);
            self::assertStringContainsString('for update', $putSql);
            self::assertStringContainsString('where sys_settings.version = ?', $putSql);

            // Stale put must fail without overwriting V2.
            try {
                $store->put(SettingsScope::site($tenantId, $siteId), 'app', 'title', 'V3', expectedVersion: 1);
                self::fail('Expected SettingVersionConflictException for stale put().');
            } catch (SettingVersionConflictException $e) {
                self::assertSame(1, $e->expectedVersion);
                self::assertSame(2, $e->actualVersion);
            }

            // Stale forget must fail and leave V2 untouched.
            try {
                $store->forget('site', $tenantId, $siteId, 'app', 'title', expectedVersion: 1);
                self::fail('Expected SettingVersionConflictException for stale forget().');
            } catch (SettingVersionConflictException $e) {
                self::assertSame(1, $e->expectedVersion);
                self::assertSame(2, $e->actualVersion);
            }
            self::assertSame('V2', $store->get('app', 'title', $tenantId, $siteId));

            // forget() with expectedVersion on a missing key must fail.
            try {
                $store->forget('site', $tenantId, $siteId, 'app', 'missing', expectedVersion: 1);
                self::fail('Expected SettingVersionConflictException for missing key.');
            } catch (SettingVersionConflictException $e) {
                self::assertSame(1, $e->expectedVersion);
                self::assertNull($e->actualVersion);
            }

            $conn->flushQueryLog();
            self::assertTrue($store->forget('site', $tenantId, $siteId, 'app', 'title', expectedVersion: 2));
            $forgetLog = array_map(
                static fn (array $entry): string => strtolower($entry['query']),
                $conn->getQueryLog(),
            );
            $forgetSql = implode("\n", $forgetLog);
            self::assertStringContainsString('for update', $forgetSql);
            self::assertStringContainsString('delete from "sys_settings"', $forgetSql);
            self::assertStringContainsString('"version" = ?', $forgetSql);
        } finally {
            $conn->disableQueryLog();
            $conn->flushQueryLog();
        }
    }

    public function test_settings_registrar_wires_config_and_rotate_secrets_command(): void
    {
        $conn = $this->connection;
        $dbManager = $this->dbManager;
        self::assertInstanceOf(Connection::class, $conn);
        self::assertInstanceOf(DatabaseManager::class, $dbManager);

        $k1 = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
        $k2 = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
        $tenantId = '01950000-0000-7000-8000-000000000010';
        $siteId = '01950000-0000-7000-8000-000000000100';

        $app = new Application(dirname(__DIR__, 3));
        $events = new Dispatcher($app);
        $app->instance('db', $dbManager);
        $app->instance(DatabaseManager::class, $dbManager);
        $app->instance('events', $events);
        $app->instance('config', new ConfigRepository([
            'settings' => [
                'active_kid' => 'k1',
                'keys' => [
                    'k1' => 'base64:'.base64_encode($k1),
                    'k2' => 'base64:'.base64_encode($k2),
                ],
                'env_locked' => ['locked.mode'],
            ],
        ]));

        (new ConfigRegistrar)->register($app);
        (new SettingsRegistrar)->register($app);

        self::assertTrue($app->make(SettingsSchemaRegistry::class)->isEnvLocked('locked', 'mode'));
        self::assertSame('k1', $app->make(SettingsSecretCipher::class)->activeKid());

        $store = $app->make(CascadeSettingsStore::class);
        try {
            $store->put(SettingsScope::global(), 'locked', 'mode', 'override');
            self::fail('Expected InvalidArgumentException for env-locked key from config.');
        } catch (InvalidArgumentException) {
            // Expected.
        }

        $store->put(SettingsScope::site($tenantId, $siteId), 'payments', 'token', 'tok_secret_1', isSecret: true);
        $rawBefore = $conn->table('sys_settings')
            ->where('namespace', 'payments')
            ->where('setting_key', 'token')
            ->value('value_json');
        self::assertIsString($rawBefore);
        $beforeDecoded = json_decode($rawBefore, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($beforeDecoded);
        self::assertSame('xchacha20poly1305', $beforeDecoded['$enc']);
        self::assertSame('k1', $beforeDecoded['kid']);

        $artisan = new ArtisanApplication($app, $events, 'test');
        $artisan->add($app->make(RotateSettingsSecretsCommand::class));
        $exitCode = $artisan->call('flex:settings:rotate-secrets', ['--to-kid' => 'k2', '--json' => true]);
        self::assertSame(0, $exitCode);

        $output = json_decode(trim($artisan->output()), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($output);
        self::assertTrue($output['ok'] ?? false);
        self::assertSame('k2', $output['toKid'] ?? null);
        self::assertFalse($output['dryRun'] ?? true);
        self::assertGreaterThanOrEqual(2, $output['rotated'] ?? 0);

        $rawAfter = $conn->table('sys_settings')
            ->where('namespace', 'payments')
            ->where('setting_key', 'token')
            ->value('value_json');
        self::assertIsString($rawAfter);
        $afterDecoded = json_decode($rawAfter, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($afterDecoded);
        self::assertSame('k2', $afterDecoded['kid']);
        self::assertSame('tok_secret_1', $store->get('payments', 'token', $tenantId, $siteId));

        // Empty settings.keys still allows resolving CascadeSettingsStore for non-secret settings.
        $noKeyApp = new Application(dirname(__DIR__, 3));
        $noKeyApp->instance('db', $dbManager);
        $noKeyApp->instance(DatabaseManager::class, $dbManager);
        $noKeyApp->instance('config', new ConfigRepository([
            'settings' => [
                'active_kid' => 'k1',
                'keys' => [],
                'env_locked' => [],
            ],
        ]));
        (new ConfigRegistrar)->register($noKeyApp);
        (new SettingsRegistrar)->register($noKeyApp);
        $noKeyStore = $noKeyApp->make(CascadeSettingsStore::class);
        $noKeyStore->put(SettingsScope::site($tenantId, $siteId), 'ui', 'color', 'blue', publicSafe: true);
        self::assertSame('blue', $noKeyStore->get('ui', 'color', $tenantId, $siteId));
    }
}
