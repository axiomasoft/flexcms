<?php

declare(strict_types=1);

namespace Tests\Feature\Extensions;

use Flex\Access\Contracts\AccessChecker;
use Flex\Extensions\ClaimRequest;
use Flex\Extensions\Enums\ActivationProfile;
use Flex\Extensions\PackageStore;
use Flex\Extensions\PackageStoreOptions;
use Flex\Extensions\Packman\ActivationWorker;
use Flex\Extensions\Packman\HandlerPolicy;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Enums\PrincipalType;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\System\Contracts\InstallationMarkerReader;
use Flex\System\Release\WriteBarrier;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Contracts\Lifecycle\ModuleLifecycle;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Packman\Modules\Data\Lifecycle\ModuleStatus;
use Packman\Modules\Enums\Lifecycle\DisableReason;
use Packman\Modules\Enums\Lifecycle\ModuleState;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;
use Tests\Support\Publisher\PublisherKeyring;
use Tests\Support\TestEnvironment;

require_once dirname(__DIR__, 2).'/Support/Publisher/PublisherKeyring.php';

abstract class ExtensionTestCase extends TestCase
{
    protected const string INSTALL_ID = '01950000-0000-7000-8000-000000000001';

    protected const string TENANT_ID = '01950000-0000-7000-8000-000000000010';

    protected const string SITE_ID = '01950000-0000-7000-8000-000000000100';

    protected const string ACTOR_ID = '01950000-0000-7000-8000-000000000099';

    protected const string ENTITLEMENT_ID = '01950000-0000-7000-8000-000000000500';

    protected const string EPOCH_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected const string EPOCH_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    protected string $schemaName = '';

    protected ?Container $previousContainer = null;

    protected ?ConnectionInterface $connection = null;

    protected ?Application $app = null;

    protected ?PublisherKeyring $keys = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->schemaName = 'p08_ext_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $this->app = $app;
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'));
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();

        $app->instance('db', $capsule->getDatabaseManager());
        $app->instance('db.schema', $capsule->getConnection()->getSchemaBuilder());
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $this->connection = $capsule->getConnection();
        DB::statement("CREATE SCHEMA {$this->schemaName}");
        DB::statement("SET search_path TO {$this->schemaName}");

        $app->instance(AccessChecker::class, new class implements AccessChecker
        {
            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return true;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return true;
            }
        });

        $boxedContext = new TenantContext(
            account: new AccountRef(self::TENANT_ID, 'boxed', 'active', [], []),
            workspace: null,
            boxed: true,
        );
        $app->singleton(ClaimRequest::class);
        $app->instance(ActivationProfile::class, ActivationProfile::Cms);
        $app->singleton(ActivationWorker::class);
        $app->singleton(HandlerPolicy::class, static fn (Application $c): HandlerPolicy => new HandlerPolicy(
            $c->make(TenantContextResolver::class), ActivationProfile::Cms, $c->make(ActivationWorker::class), true,
        ));
        $app->instance(WriteBarrier::class, new WriteBarrier(failClosedWhenUnconfigured: false));
        $app->instance(PackageStore::class, new PackageStore(new PackageStoreOptions, dirname(__DIR__, 3), ActivationProfile::Cms));
        $installation = self::createStub(InstallationMarkerReader::class);
        $installation->method('findInstallation')->willReturn((object) ['active_release' => 'b1']);
        $app->instance(InstallationMarkerReader::class, $installation);
        $modules = self::createStub(ModuleRegistry::class);
        $modules->method('isActive')->willReturn(true);
        $app->instance(ModuleRegistry::class, $modules);
        $app->instance(TenantContextResolver::class, new readonly class($boxedContext) implements TenantContextResolver
        {
            public function __construct(private TenantContext $context) {}

            public function current(): TenantContext
            {
                return $this->context;
            }
        });
        $app->singleton(ModuleActivationGate::class, static fn (Application $c): ModuleActivationGate => $c->make(HandlerPolicy::class));
        $app->singleton(ModuleLifecycle::class, static fn (): ModuleLifecycle => new class implements ModuleLifecycle
        {
            private ModuleState $state = ModuleState::Available;

            public function enable(string $module, string $edition = 'standard', bool $cascade = false): void
            {
                if ($module === HandlerPolicy::MODULE) {
                    $this->state = ModuleState::Enabled;
                }
            }

            public function disable(string $module, DisableReason $reason, bool $cascade = false): void
            {
                if ($module === HandlerPolicy::MODULE) {
                    $this->state = ModuleState::Disabled;
                }
            }

            public function uninstall(string $module, bool $keepData = true): void
            {
                if ($module === HandlerPolicy::MODULE) {
                    $this->state = ModuleState::Purged;
                }
            }

            public function upgrade(string $module): void {}

            public function repair(string $module): void {}

            public function status(string $module): ModuleStatus
            {
                $dbVersion = $this->state === ModuleState::Available ? null : '1.0.0';

                return new ModuleStatus(
                    name: $module,
                    state: $this->state,
                    codeVersion: '1.0.0',
                    dbVersion: $dbVersion,
                    pendingUpgrade: false,
                    edition: 'standard',
                );
            }
        });

        $this->keys = PublisherKeyring::deterministicTestFixture();
        $this->runMigrationFile(dirname(__DIR__, 3).'/core/extensions/database/migrations/2026_12_30_000300_create_ext_tables.php');
    }

    protected function tearDown(): void
    {
        if ($this->connection instanceof ConnectionInterface && $this->schemaName !== '') {
            DB::statement('SET search_path TO public');
            DB::statement("DROP SCHEMA IF EXISTS {$this->schemaName} CASCADE");
        }
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    protected function services(): Application
    {
        return $this->app ?? throw new \LogicException('Application not initialized.');
    }

    protected function conn(): ConnectionInterface
    {
        return $this->connection ?? throw new \LogicException('DB connection not initialized.');
    }

    protected function keyring(): PublisherKeyring
    {
        return $this->keys ?? throw new \LogicException('Keyring not initialized.');
    }

    protected function makeContext(string $epoch = self::EPOCH_A): ExecutionContext
    {
        return new ExecutionContext(
            installationId: self::INSTALL_ID,
            tenantId: self::TENANT_ID,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension(self::TENANT_ID, 'site', self::SITE_ID),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: $epoch,
            appId: '01950000-0000-7000-8000-000000000002',
        );
    }

    protected function makePrincipal(string $id = self::ACTOR_ID): Principal
    {
        return new readonly class($id) implements Principal
        {
            public function __construct(private string $id) {}

            public function principalId(): string
            {
                return $this->id;
            }

            public function principalType(): PrincipalType
            {
                return PrincipalType::User;
            }
        };
    }

    /** @param array<string, mixed> $overrides */
    protected function signBlockData(array $overrides = []): string
    {
        $keyring = $this->keyring();
        $payload = $overrides + [
            'format' => 'block-data.v1',
            'kid' => $keyring->keyForRole('block_data')['kid'],
            'publisher' => 'issuer-test',
            'packageId' => 'pickup.terms',
            'version' => '1.0.0',
            'renderer' => 'notice.v1',
            'hostContract' => 'extension.v1',
            'allowedProfiles' => ['cms', 'store'],
            'fields' => [['key' => 'caption', 'type' => 'plainText', 'required' => true, 'maxLength' => 80]],
            'values' => ['caption' => 'Покажите номер заказа при выдаче'],
            'fallback' => 'pickup-info-link',
            'permissions' => [],
        ];

        return $keyring->signEnvelope('block_data', $payload);
    }

    protected function seedPurchase(string $digest, string $packageId = 'pickup.terms', string $version = '1.0.0'): void
    {
        $this->conn()->table('ext_purchases')->updateOrInsert(
            ['installation_id' => self::INSTALL_ID, 'package_id' => $packageId],
            [
                'entitlement_id' => self::ENTITLEMENT_ID,
                'receipt_digest' => $digest,
                'status' => 'active',
                'site_id' => self::SITE_ID,
                'publisher' => 'issuer-test',
                'version' => $version,
                'profile' => 'cms',
                'expires_at' => null,
                'revoked_at' => null,
            ],
        );
    }

    protected function runMigrationFile(string $path): void
    {
        /** @var object $migration */
        $migration = require $path;
        if (method_exists($migration, 'up')) {
            $migration->up();
        }
    }
}
