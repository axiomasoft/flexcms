<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use Flex\Foundation\Settings\CascadeSettingsStore;
use Flex\Foundation\Settings\SettingsScope;
use Flex\Foundation\Settings\Exceptions\SettingValueTooLargeException;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestEnvironment;

final class SiteSettingsCascadeTest extends TestCase
{
    private string $schemaName = '';

    private ?Connection $connection = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schemaName = 'p03_settings_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'pgsql');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();

        $conn = $capsule->getConnection('pgsql');
        $conn->statement("CREATE SCHEMA {$this->schemaName}");
        $conn->statement("SET search_path TO {$this->schemaName}");
        $conn->statement(<<<'SQL'
            CREATE TABLE sys_settings (
                id             uuid PRIMARY KEY,
                tenant_id      uuid NULL,
                scope_type     varchar(32) COLLATE "C" NOT NULL DEFAULT 'global',
                scope_id       uuid NULL,
                scope_key      varchar(128) COLLATE "C" NULL,
                namespace      varchar(64) COLLATE "C" NOT NULL,
                setting_key    varchar(128) COLLATE "C" NOT NULL,
                value_json     jsonb NOT NULL,
                is_secret      boolean NOT NULL DEFAULT false,
                public_safe    boolean NOT NULL DEFAULT false,
                autoload       boolean NOT NULL DEFAULT false,
                schema_version integer NOT NULL DEFAULT 1,
                version        bigint NOT NULL DEFAULT 1,
                updated_at     timestamptz(6) NOT NULL,
                CONSTRAINT sys_settings_scope_ck CHECK (
                    (
                        (scope_type = 'global' AND tenant_id IS NULL AND scope_id IS NULL AND scope_key IS NULL)
                        OR (scope_type = 'tenant' AND tenant_id IS NOT NULL AND scope_id IS NULL AND scope_key IS NULL)
                        OR (scope_type NOT IN ('global', 'tenant')
                            AND scope_type ~ '^[a-z][a-z0-9_]{1,31}$'
                            AND tenant_id IS NOT NULL
                            AND num_nonnulls(scope_id, scope_key) = 1)
                    ) IS TRUE
                ),
                CONSTRAINT sys_settings_secret_ck CHECK (NOT (is_secret AND public_safe)),
                CONSTRAINT sys_settings_no_secret_autoload_ck CHECK ((NOT (is_secret AND autoload)) IS TRUE)
            )
            SQL);
        $conn->statement(<<<'SQL'
            CREATE UNIQUE INDEX sys_settings_key_uq
                ON sys_settings (
                    COALESCE(tenant_id, '00000000-0000-0000-0000-000000000000'::uuid),
                    scope_type,
                    COALESCE(scope_id::text, ''),
                    COALESCE(scope_key, ''),
                    namespace,
                    setting_key
                )
            SQL);
        $conn->statement(<<<'SQL'
            CREATE INDEX sys_settings_autoload_ix
                ON sys_settings (tenant_id, scope_type, scope_id)
                WHERE autoload IS TRUE
            SQL);

        $this->connection = $conn;
    }

    protected function tearDown(): void
    {
        if ($this->connection instanceof Connection && $this->schemaName !== '') {
            $this->connection->statement('SET search_path TO public');
            $this->connection->statement("DROP SCHEMA IF EXISTS {$this->schemaName} CASCADE");
            $this->connection->disconnect();
        }
        parent::tearDown();
    }

    public function test_cascade_overrides_hide_secrets_from_guest_and_enforce_autoload_limit(): void
    {
        $conn = $this->connection;
        self::assertInstanceOf(Connection::class, $conn);
        $store = new CascadeSettingsStore($conn);

        $tenantId = '01950000-0000-7000-8000-000000000010';
        $siteId = '01950000-0000-7000-8000-000000000100';

        $store->put(SettingsScope::global(), 'site', 'theme', 'default', publicSafe: true, autoload: true);
        $store->put(SettingsScope::tenant($tenantId), 'site', 'theme', 'corp', publicSafe: true, autoload: true);
        $store->put(SettingsScope::site($tenantId, $siteId), 'site', 'theme', 'brand', publicSafe: true, autoload: true);
        $store->put(SettingsScope::site($tenantId, $siteId), 'payments', 'api_secret', 'sk_live_hidden', isSecret: true, publicSafe: false, autoload: false);

        // Cascade resolution: site overrides tenant overrides global.
        self::assertSame('default', $store->get('site', 'theme'));
        self::assertSame('corp', $store->get('site', 'theme', $tenantId));
        self::assertSame('brand', $store->get('site', 'theme', $tenantId, $siteId));

        // Secrets are hidden from guests.
        self::assertSame('sk_live_hidden', $store->get('payments', 'api_secret', $tenantId, $siteId, forGuest: false));
        self::assertNull($store->get('payments', 'api_secret', $tenantId, $siteId, forGuest: true));
        self::assertSame(['site.theme' => 'brand'], $store->publicAutoload($tenantId, $siteId));

        // is_secret && public_safe MUST be rejected.
        try {
            $store->put(SettingsScope::site($tenantId, $siteId), 'payments', 'bad', 'x', isSecret: true, publicSafe: true);
            self::fail('Expected InvalidArgumentException for secret+public_safe.');
        } catch (InvalidArgumentException) {
            // Expected.
        }

        // Autoload > 64 KB MUST throw SettingValueTooLargeException.
        $this->expectException(SettingValueTooLargeException::class);
        $store->put(SettingsScope::site($tenantId, $siteId), 'perf', 'blob', str_repeat('a', 70000), publicSafe: true, autoload: true);
    }
}
