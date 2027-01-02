<?php

declare(strict_types=1);

namespace Tests\Feature\Seo;

use Flex\AdminKit\Components\JsonSchemaSettingsForm;
use Flex\Foundation\Settings\CascadeSettingsStore;
use Flex\Foundation\Settings\Exceptions\SettingVersionConflictException;
use Flex\Foundation\Settings\SettingsScope;
use Flex\Foundation\Settings\SettingsSecretCipher;
use Flex\Panels\Registries\SettingsFormRegistry;
use Flex\Seo\Settings\SeoSettingsDto;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestEnvironment;

final class SettingsFormSecretTest extends TestCase
{
    private string $schemaName = '';

    private ?Connection $connection = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schemaName = 'p07_seo_settings_'.bin2hex(random_bytes(4));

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

    public function test_secret_is_never_hydrated_and_saving_other_field_does_not_overwrite_secret_or_flatten_cascade(): void
    {
        $conn = $this->connection;
        self::assertInstanceOf(Connection::class, $conn);

        $key = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
        $cipher = new SettingsSecretCipher('k1', ['k1' => $key]);
        $panelsSchemas = (new SettingsFormRegistry)->registerDto(SeoSettingsDto::NAMESPACE, SeoSettingsDto::class);
        $store = new CascadeSettingsStore($conn, schemas: $panelsSchemas->foundation(), cipher: $cipher);

        $tenantId = '01950000-0000-7000-8000-000000000010';
        $siteId = '01950000-0000-7000-8000-000000000100';

        // Seed inherited global titleTemplate and site-level secret token.
        $store->put(SettingsScope::global(), 'seo', 'titleTemplate', '{{ title }} | Global', publicSafe: true);
        $store->put(SettingsScope::site($tenantId, $siteId), 'seo', 'analyticsApiToken', 'super-secret-token-42', isSecret: true);

        $hydrated = JsonSchemaSettingsForm::hydrateForScope(
            store: $store,
            connection: $conn,
            namespace: SeoSettingsDto::NAMESPACE,
            schema: SeoSettingsDto::schema(),
            scopeType: 'site',
            tenantId: $tenantId,
            scopeId: $siteId,
            registry: null,
            formRegistry: $panelsSchemas,
        );

        // 1. Plaintext secret MUST NEVER appear in hydrated Livewire snapshot state.
        self::assertNull($hydrated['state']['analyticsApiToken']);
        self::assertTrue($hydrated['hasSecrets']['analyticsApiToken']);
        self::assertSame('{{ title }} | Global', $hydrated['state']['titleTemplate']);
        self::assertFalse($hydrated['overrides']['titleTemplate']);

        // 2. Saving another field (and submitting placeholder '••••' for secret) must NOT touch secret
        //    and must NOT flatten untouched inherited fields.
        $submitted = $hydrated['state'];
        $submitted['titleTemplate'] = '{{ title }} | Site';
        $submitted['analyticsApiToken'] = JsonSchemaSettingsForm::SECRET_PLACEHOLDER;

        $savedKeys = JsonSchemaSettingsForm::saveOverrides(
            store: $store,
            namespace: SeoSettingsDto::NAMESPACE,
            schema: SeoSettingsDto::schema(),
            scopeType: 'site',
            tenantId: $tenantId,
            scopeId: $siteId,
            submittedState: $submitted,
            baselineState: $hydrated['state'],
            expectedVersions: $hydrated['versions'],
            foundationSchemas: $panelsSchemas->foundation(),
        );

        self::assertSame(['titleTemplate'], $savedKeys);
        self::assertSame('super-secret-token-42', $store->get('seo', 'analyticsApiToken', $tenantId, $siteId));
        self::assertSame('{{ title }} | Site', $store->get('seo', 'titleTemplate', $tenantId, $siteId));

        // Clean keys stored under namespace='seo', setting_key='titleTemplate' (no double 'seo.seo.').
        $rawKey = $conn->table('sys_settings')
            ->where('scope_type', 'site')
            ->where('namespace', 'seo')
            ->where('setting_key', 'titleTemplate')
            ->exists();
        self::assertTrue($rawKey);
        self::assertFalse($conn->table('sys_settings')->where('setting_key', 'seo.titleTemplate')->exists());

        // 3. Optimistic lock expectedVersion mismatch throws 409 SettingVersionConflictException.
        $rehydrated = JsonSchemaSettingsForm::hydrateForScope(
            store: $store,
            connection: $conn,
            namespace: SeoSettingsDto::NAMESPACE,
            schema: SeoSettingsDto::schema(),
            scopeType: 'site',
            tenantId: $tenantId,
            scopeId: $siteId,
            registry: null,
            formRegistry: $panelsSchemas,
        );
        self::assertSame(1, $rehydrated['versions']['titleTemplate']);
        $store->put(SettingsScope::site($tenantId, $siteId), 'seo', 'titleTemplate', '{{ title }} | V2', publicSafe: true, expectedVersion: 1);

        try {
            JsonSchemaSettingsForm::saveOverrides(
                store: $store,
                namespace: SeoSettingsDto::NAMESPACE,
                schema: SeoSettingsDto::schema(),
                scopeType: 'site',
                tenantId: $tenantId,
                scopeId: $siteId,
                submittedState: ['titleTemplate' => '{{ title }} | Stale'],
                baselineState: $rehydrated['state'],
                expectedVersions: $rehydrated['versions'],
                foundationSchemas: $panelsSchemas->foundation(),
            );
            self::fail('Expected SettingVersionConflictException on stale expectedVersion.');
        } catch (SettingVersionConflictException) {
            self::addToAssertionCount(1);
        }

        // 4. Resetting override via forget() restores parent global value.
        self::assertTrue(JsonSchemaSettingsForm::resetOverride(
            store: $store,
            scope: SettingsScope::site($tenantId, $siteId),
            namespace: SeoSettingsDto::NAMESPACE,
            settingKey: 'titleTemplate',
            expectedVersion: 2,
        ));
        self::assertSame('{{ title }} | Global', $store->get('seo', 'titleTemplate', $tenantId, $siteId));

        // 5. Guest request on non-public site override returns null without falling back to global.
        $store->put(SettingsScope::site($tenantId, $siteId), 'seo', 'titleTemplate', 'Private Site', publicSafe: false);
        self::assertNull($store->get('seo', 'titleTemplate', $tenantId, $siteId, forGuest: true));
    }
}
