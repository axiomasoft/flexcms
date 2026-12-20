<?php

declare(strict_types=1);

namespace Tests\Feature\Publication;

use App\Providers\PublicationBindings;
use CoreX\Access\Enums\Scope;
use CoreX\Access\Roles\RoleAdministration;
use CoreX\Context\Data\PhysicalBinding;
use CoreX\Context\Laravel\DatabaseScopeControl;
use CoreX\Media\Data\MediaAction;
use FlexCMS\Content\Blocks\Heading\Definition as HeadingDefinition;
use FlexCMS\Content\Blocks\TextMedia\Definition as TextMediaDefinition;
use FlexCMS\Content\ContentModule;
use FlexCMS\Content\ContentServiceProvider;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\InternalLink;
use FlexCMS\Content\Documents\MenuBody;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Content\Schema\ContentSchemaManifest;
use FlexCMS\Content\SealRequest;
use FlexCMS\Content\SealRevision;
use FlexCMS\Delivery\Schema\ApplySchema;
use FlexCMS\Delivery\Schema\CompareSchema;
use FlexCMS\Delivery\Schema\DisposableDatabaseGuard;
use FlexCMS\Delivery\Schema\PlanSchema;
use FlexCMS\Delivery\Schema\SchemaCatalogSnapshot;
use FlexCMS\Delivery\Schema\SchemaPolicy;
use FlexCMS\MediaPublication\AllowPublication;
use FlexCMS\MediaPublication\Contracts\RestrictionJournal;
use FlexCMS\MediaPublication\ImageUse;
use FlexCMS\MediaPublication\MediaPublicationModule;
use FlexCMS\MediaPublication\MediaPublicationServiceProvider;
use FlexCMS\MediaPublication\PreparedGrant;
use FlexCMS\MediaPublication\PrepareGrant;
use FlexCMS\MediaPublication\SourceRef;
use FlexCMS\MediaPublication\SourceUpload;
use FlexCMS\MediaPublication\StoreSource;
use FlexCMS\Publication\Data\ImpactReport;
use FlexCMS\Publication\Data\PublicationCandidate;
use FlexCMS\Publication\Data\PublicationReceipt;
use FlexCMS\Publication\Internal\ReleaseStore;
use FlexCMS\Publication\PublicationModule;
use FlexCMS\Publication\PublicationServiceProvider;
use FlexCMS\Render\CompileBlocks;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\Context\PublicAction;
use FlexCMS\Sites\Context\PublicExecution;
use FlexCMS\Sites\Context\SiteExecution;
use FlexCMS\Sites\Installation\CreateFirstAdmin;
use FlexCMS\Sites\Installation\CreateFirstSite;
use FlexCMS\Sites\Installation\FirstAdminInput;
use FlexCMS\Sites\Installation\SiteSeed;
use FlexCMS\Sites\Installation\VerifiedInstall;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteInput;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Packman\Schema\Contracts\Migration\ModuleMigrationBoundary;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSets;
use RuntimeException;
use Studio\Pickup\Blocks\PickupPoints\Definition as PickupDefinition;
use Studio\Pickup\PickupModule;
use Studio\Pickup\PickupServiceProvider;
use Studio\Pickup\Queries\CollectionKey;
use Studio\Pickup\Queries\PreparePointSnapshot;
use Studio\Pickup\Queries\RecordSnapshot;

require_once dirname(__DIR__, 3).'/packages/content/src/autoload.php';
require_once dirname(__DIR__, 3).'/packages/media-publication/src/autoload.php';
require_once dirname(__DIR__, 3).'/packages/studio-pickup/src/autoload.php';
require_once dirname(__DIR__, 3).'/packages/render/autoload.php';
require_once dirname(__DIR__, 3).'/packages/publication/src/autoload.php';
require_once dirname(__DIR__, 3).'/app/Publication/autoload.php';
if (is_file(getcwd().'/packages/delivery/src/Schema/autoload.php')) {
    require_once getcwd().'/packages/delivery/src/Schema/autoload.php';
} else {
    require_once dirname(__DIR__, 3).'/packages/delivery/src/Schema/autoload.php';
}

abstract class PublicationTestCase extends TestCase
{
    protected const string INSTALL = '00000000-0000-7000-8000-000000000001';
    protected const string ACCOUNT = '00000000-0000-7000-8000-000000000002';
    protected const string EDITOR = '00000000-0000-7000-8000-000000000003';
    protected const string ADMIN = '00000000-0000-7000-8000-000000000004';
    protected const string OTHER = '00000000-0000-7000-8000-000000000005';
    protected const string SITE_A = '00000000-0000-7000-8000-000000000006';
    protected const string SITE_B = '00000000-0000-7000-8000-000000000007';
    protected const string PUBLISHER = '00000000-0000-7000-8000-000000000010';
    protected const string EXT_ADMIN = '00000000-0000-7000-8000-000000000011';
    protected const string CONSUMER_DELIVERY = '00000000-0000-7000-8000-000000000008';
    protected const string CONSUMER_IMG_PAGE = '00000000-0000-7000-8000-000000000009';

    protected string $repoRoot;
    protected string $profile;
    protected string $topology = '';
    protected string $workDir = '';
    protected string $workMarker = '';
    protected SiteScope $siteA;
    protected SiteScope $siteB;
    protected SiteUser $editorA;
    protected SiteUser $publisherA;
    protected SiteUser $extAdminA;
    protected SiteUser $editorB;
    protected SiteUser $adminA;
    protected string $editorRoleId;
    protected string $publisherRoleId;
    protected string $extAdminRoleId;
    protected DisposableDatabaseGuard $guard;
    protected BlockRegistry $registry;
    protected PublicationTestJournal $journal;
    /** @var array<string, mixed> */
    protected array $schemaMap = [];
    /** @var array<string, array<string, mixed>> */
    private static array $schemaMapCache = [];

    public function createApplication(): Application
    {
        /** @var Application $app */
        $app = require getcwd().'/bootstrap/app.php';
        $this->traitsUsedByTest = class_uses_recursive(static::class);
        $providers = $this->publicationProviders();
        $app->booting(static function () use ($app, $providers): void {
            foreach ($providers as $provider) { $app->register($provider); }
        });
        $app->make(Kernel::class)->bootstrap();
        if (!is_string($app['config']->get('app.key')) || $app['config']->get('app.key') === '') {
            $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('t', 32)));
        }

        return $app;
    }

    protected function publicationProviders(): array
    {
        return [MediaPublicationServiceProvider::class, ContentServiceProvider::class,
            PickupServiceProvider::class, PublicationServiceProvider::class, PublicationBindings::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = dirname(__DIR__, 3);
        $this->profile = (string) (getenv('PROFILE') ?: 'cms');
        $this->guard = DisposableDatabaseGuard::fromEnvironment();

        $builtMap = getcwd().'/profiles/schema-map.json';
        $mapPath = is_file($builtMap) ? $builtMap : $this->repoRoot.'/profiles/schema-map.json';
        if (!isset(self::$schemaMapCache[$mapPath])) {
            self::$schemaMapCache[$mapPath] = json_decode((string) file_get_contents($mapPath), true, flags: JSON_THROW_ON_ERROR);
        }
        $this->schemaMap = self::$schemaMapCache[$mapPath];

        $this->workDir = sys_get_temp_dir().'/t11-work-'.bin2hex(random_bytes(6));
        mkdir($this->workDir, 0755, true);
        $this->workMarker = bin2hex(random_bytes(16));
        file_put_contents($this->workDir.'/.t11-disposable', $this->workMarker);

        $this->bootstrapAllSchemas();
        $this->provisionSitesAndRoles();

        $this->configureRestrictionJournal();

        $this->registry = $this->compileBlockRegistry('b1', $this->workDir.'/release-b1');
        $this->app->instance(BlockRegistry::class, $this->registry);
        $this->app->make(ReleaseStore::class)->register($this->registry);
    }

    protected function configureRestrictionJournal(): void
    {
        $directory = $this->workDir.'/operator-c10';
        mkdir($directory, 0700);
        $secret = bin2hex(random_bytes(32));
        // Provision the synthetic host journal before any scoped service is resolved.
        (new \FlexCMS\Delivery\Recovery\RestrictionJournal($directory, $secret))->seedBase(
            self::INSTALL, $this->siteA->physical->restoreEpoch, 0, str_repeat('0', 64));
        config(['media_restrictions' => ['installation_id' => self::INSTALL, 'directory' => $directory, 'secret' => $secret]]);
        self::assertInstanceOf(\FlexCMS\Delivery\Recovery\MediaRestrictionJournalAdapter::class,
            app(RestrictionJournal::class));

        DB::connection('control')->statement('CREATE TABLE IF NOT EXISTS test_t11_restrictions (
            position bigserial PRIMARY KEY,
            installation_id uuid NOT NULL,
            site_id uuid,
            change_id text NOT NULL,
            target text NOT NULL,
            stage text NOT NULL,
            UNIQUE (installation_id, change_id, stage)
        )');
        $this->journal = new PublicationTestJournal($this->siteA->physical->restoreEpoch);
        // SiteExecution clears scoped instances; keep the same fault-injection journal per test.
        $journal = $this->journal;
        $this->app->scoped(RestrictionJournal::class, static fn () => $journal);
    }

    protected function tearDown(): void
    {
        if ($this->app !== null) {
            if ($this->app->bound(ReleaseStore::class)) {
                $this->app->make(ReleaseStore::class)->clear();
            }
            foreach (['pgsql', 'control', 'reader_a', 't11_observer', 't11_race_obs'] as $connName) {
                try {
                    DB::purge($connName);
                } catch (\Throwable) {
                }
            }
        }
        if ($this->topology !== '' && is_file($this->topology)) {
            @unlink($this->topology);
            putenv('SITES_TOPOLOGY');
        }
        if ($this->workDir !== '' && is_dir($this->workDir)) {
            $this->disposeWorkDir($this->workDir, $this->workMarker);
        }
        parent::tearDown();

        Model::clearBootedModels();
        Facade::clearResolvedInstances();

        // Release heavy per-test references so multi-profile (cms + store/Commerz) runs stay well under 128M memory_limit.
        $this->schemaMap = [];
        unset(
            $this->registry,
            $this->journal,
            $this->siteA,
            $this->siteB,
            $this->editorA,
            $this->publisherA,
            $this->extAdminA,
            $this->editorB,
            $this->adminA,
            $this->guard,
        );
        gc_collect_cycles();
        gc_mem_caches();
    }

    protected function disposeWorkDir(string $dir, string $token): void
    {
        $real = realpath($dir);
        $markerFile = $dir.'/.t11-disposable';
        if ($real === false || $real !== $dir || !is_file($markerFile) || !hash_equals($token, (string) file_get_contents($markerFile))) {
            throw new RuntimeException('disposable work directory marker required', 403);
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $entry) {
            if ($entry->isDir()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($real);
    }

    protected function bootstrapAllSchemas(): void
    {
        foreach (['control' => 'DB_CONTROL_DATABASE', 'pgsql' => 'DB_DATABASE'] as $conn => $env) {
            $dbName = (string) getenv($env);
            $this->guard->resetPublicSchema(DB::connection($conn), $dbName);
            DB::purge($conn);
            $kernel = app(Kernel::class);
            $code = $kernel->call('flexcms:schema', [
                '--mode' => 'apply',
                '--connection' => $conn,
                '--database' => $dbName,
                '--profile' => $this->profile,
            ]);
            self::assertSame(0, $code, $kernel->output());
        }

        // Apply Content, MediaPublication, StudioPickup, and Publication sets through real Packman PlanSchema + SchemaMigrator!
        $plan = $this->planPublicationStack();
        self::assertSame([], $plan->compatibilityIssues);
        $migrator = app(SchemaMigrator::class);
        $setIds = [
            ContentModule::SET_ID,
            'flexcms/media-publication:tenant',
            'studio/pickup:tenant',
            PublicationModule::SET_ID,
        ];
        $applied = $migrator->migrateSets($setIds, 'pgsql');
        self::assertContains('2026_12_16_000300_create_pub_tables', $applied);
        // Replay must be idempotent (0 new migrations).
        self::assertSame([], $migrator->migrateSets($setIds, 'pgsql'));
    }

    /**
     * @param ?array<string, mixed> $pubSpecOverride
     * @param list<string> $extraSetIds
     */
    protected function planPublicationStack(?array $pubSpecOverride = null, array $extraSetIds = []): \FlexCMS\Delivery\Schema\SchemaPlan
    {
        $database = (string) getenv('DB_DATABASE');
        $profileSpec = $this->schemaMap['profiles'][$this->profile];
        $contentManifest = ContentSchemaManifest::load($this->repoRoot);
        $mediaSpec = json_decode((string) file_get_contents($this->repoRoot.'/packages/media-publication/schema-map.json'), true, flags: JSON_THROW_ON_ERROR);
        $pickupRaw = json_decode((string) file_get_contents($this->repoRoot.'/packages/studio-pickup/schema-map.json'), true, flags: JSON_THROW_ON_ERROR);
        $pubSpec = $pubSpecOverride ?? json_decode((string) file_get_contents($this->repoRoot.'/packages/publication/schema-map.json'), true, flags: JSON_THROW_ON_ERROR);

        $pickupV2 = $pickupRaw['releases']['v2']['migrations'];
        $pickupSpec = [
            'id' => 'studio/pickup:tenant',
            'package' => 'studio/pickup',
            'name' => 'tenant',
            'version' => 2,
            'scope' => 'tenant',
            'lifecycle' => 'module',
            'connection' => 'app',
            'drivers' => ['pgsql'],
            'requires' => [],
            'prerequisiteSets' => ['axiomasoft/packman-modules:tenant'],
            'migrations' => array_values($pickupV2),
        ];

        $expectedSets = $contentManifest->buildExpectedSets($this->schemaMap, $this->profile, 1);
        $expectedSets['flexcms/media-publication:tenant'] = $mediaSpec;
        $expectedSets['studio/pickup:tenant'] = $pickupSpec;
        $expectedSets[PublicationModule::SET_ID] = $pubSpec;

        $allowed = [
            ...array_values($profileSpec['connections']['app']['allowedSetIds']),
            ContentModule::SET_ID,
            'flexcms/media-publication:tenant',
            'studio/pickup:tenant',
            PublicationModule::SET_ID,
        ];

        $vendor = $this->app->basePath('vendor');
        $trustedRoots = [
            'axiomasoft/azguard' => $vendor.'/axiomasoft/azguard',
            'axiomasoft/vaulter-core' => $vendor.'/axiomasoft/vaulter-core',
            'axiomasoft/vaulter-media' => $vendor.'/axiomasoft/vaulter-media',
            'axiomasoft/packman-modules' => $vendor.'/axiomasoft/packman-modules',
            'axiomasoft/packman-panels' => $vendor.'/axiomasoft/packman-panels',
            'axiomasoft/corex' => $vendor.'/axiomasoft/corex',
            'axiomasoft/corex-access' => $vendor.'/axiomasoft/corex-access',
            'axiomasoft/corex-media' => $vendor.'/axiomasoft/corex-media',
            'flexcms/delivery' => $this->app->basePath('packages/delivery'),
            'flexcms/sites' => $this->app->basePath('packages/sites'),
            ContentModule::PACKAGE => $this->repoRoot.'/packages/content',
            MediaPublicationModule::PACKAGE => $this->repoRoot.'/packages/media-publication',
            'studio/pickup' => $this->repoRoot.'/packages/studio-pickup',
            PublicationModule::PACKAGE => $this->repoRoot.'/packages/publication',
        ];
        if ($this->profile === 'store') {
            foreach (['commerz', 'commerz-catalog', 'commerz-inventory', 'commerz-pricing', 'commerz-sales', 'commerz-shipping'] as $pkg) {
                $trustedRoots['axiomasoft/'.$pkg] = $vendor.'/axiomasoft/'.$pkg;
            }
        }

        $ownerPrefixes = $profileSpec['ownerPrefixes'] + [
            ContentModule::PACKAGE => ContentModule::PREFIX,
            MediaPublicationModule::PACKAGE => 'mga',
            'studio/pickup' => 'cst',
            PublicationModule::PACKAGE => PublicationModule::PREFIX,
        ];
        $packagePrefixes = $profileSpec['packageTablePrefixes'] + [
            ContentModule::PACKAGE => ['cms_'],
            MediaPublicationModule::PACKAGE => ['mga_'],
            'studio/pickup' => ['cst_'],
            PublicationModule::PACKAGE => ['pub_'],
        ];

        $policy = new SchemaPolicy(
            releaseId: 't11-'.$this->profile.'-v1',
            profile: $this->profile,
            expectedDatabase: $database,
            allowedSetIds: $allowed,
            trustedRoots: $trustedRoots,
            ownerPrefixes: $ownerPrefixes,
            packageTablePrefixes: $packagePrefixes,
            enforceCompatibleExpansionOnly: true,
            expectedSets: $expectedSets,
        );

        $planner = new PlanSchema(
            sets: $this->app->make(SchemaSets::class),
            config: $this->app->make(ConfigRepository::class),
            migrator: $this->app->make('migrator'),
            policy: $policy,
            moduleBoundaryAvailable: $this->app->bound(ModuleMigrationBoundary::class),
        );

        return $planner->handle([
            ContentModule::SET_ID,
            'flexcms/media-publication:tenant',
            'studio/pickup:tenant',
            PublicationModule::SET_ID,
            ...$extraSetIds,
        ], 'pgsql');
    }

    protected function provisionSitesAndRoles(): void
    {
        $this->topology = (string) tempnam(sys_get_temp_dir(), 't11-sites-');
        putenv('SITES_TOPOLOGY='.$this->topology);
        $channels = [];
        if ($this->profile === 'store') {
            foreach ([self::SITE_A, self::SITE_B] as $site) {
                $channels[$site] = ['storeId' => $site, 'sellerId' => self::ACCOUNT, 'channel' => 'retail'];
            }
        }
        $deployment = (string) (getenv('SITES_DEPLOYMENT') ?: 't03');
        file_put_contents($this->topology, json_encode([
            'deployment' => $deployment,
            'installation' => self::INSTALL,
            'appCluster' => (string) getenv('T11_APP_CLUSTER'),
            'controlCluster' => (string) getenv('T11_CONTROL_CLUSTER'),
            'appDatabase' => (string) getenv('DB_DATABASE'),
            'controlDatabase' => (string) getenv('DB_CONTROL_DATABASE'),
            'appRecovery' => 'app-volume',
            'controlRecovery' => 'control-volume',
            'channels' => $channels,
        ], JSON_THROW_ON_ERROR));

        $binding = new PhysicalBinding($deployment, 'primary', 1, 'first', bin2hex(random_bytes(32)));
        DB::table('dlv_installations')->insert([
            'installation_id' => self::INSTALL,
            'activation_id' => self::INSTALL,
            'account_id' => self::ACCOUNT,
            'profile' => $this->profile,
            'deployment_id' => $deployment,
            'binding_id' => 'primary',
            'binding_generation' => 1,
            'account_incarnation' => 'first',
            'restore_epoch' => $binding->restoreEpoch,
            'stage' => 'installing',
            'desired_release' => 'b1',
            'active_release' => 'b1',
        ]);
        app(DatabaseScopeControl::class)->register(self::ACCOUNT, $binding);

        VerifiedInstall::run(function ($install): void {
            $receipt = app(CreateFirstSite::class)->handle($install, new SiteSeed(self::SITE_A, 'a.test'));
            app(CreateFirstAdmin::class)->handle($install, new FirstAdminInput($receipt->key, 'admin', 'admin-pass'));
        });
        DB::table('dlv_installations')->update(['stage' => 'ready']);
        DB::purge('pgsql');

        DB::transaction(function (): void {
            DB::table('sit_sites')->insert([
                'installation_id' => self::INSTALL,
                'site_id' => self::SITE_B,
                'account_id' => self::ACCOUNT,
                'locale' => 'ru',
                'canonical_domain' => 'b.test',
                'active' => true,
            ]);
            DB::table('sit_domains')->insert([
                'installation_id' => self::INSTALL,
                'site_id' => self::SITE_B,
                'host' => 'b.test',
            ]);
        });

        foreach ([
            ['site' => self::SITE_A, 'subject' => self::EDITOR, 'login' => 'editor', 'pass' => 'cred-e'],
            ['site' => self::SITE_A, 'subject' => self::PUBLISHER, 'login' => 'publisher', 'pass' => 'cred-p'],
            ['site' => self::SITE_A, 'subject' => self::EXT_ADMIN, 'login' => 'extadmin', 'pass' => 'cred-x'],
            ['site' => self::SITE_B, 'subject' => self::OTHER, 'login' => 'editor-b', 'pass' => 'cred-b'],
        ] as $u) {
            DB::table('sit_users')->insert([
                'installation_id' => self::INSTALL,
                'site_id' => $u['site'],
                'subject_id' => $u['subject'],
                'login_key' => $u['login'],
                'password_hash' => bcrypt($u['pass'], ['rounds' => 4]),
            ]);
        }

        DB::table('sit_nodes')->insert([
            [
                'installation_id' => self::INSTALL,
                'site_id' => self::SITE_A,
                'id' => self::CONSUMER_DELIVERY,
                'slug' => 'delivery',
                'title' => 'Выдача',
                'published_title' => 'Выдача',
            ],
            [
                'installation_id' => self::INSTALL,
                'site_id' => self::SITE_A,
                'id' => self::CONSUMER_IMG_PAGE,
                'slug' => 'img-page',
                'title' => 'Фото',
                'published_title' => 'Фото',
            ],
        ]);

        $this->siteB = $this->resolveSite('b');
        $this->siteA = $this->resolveSite('a');
        $this->editorA = app(SiteUserProvider::class)->member($this->siteA, self::EDITOR, 1);
        $this->publisherA = app(SiteUserProvider::class)->member($this->siteA, self::PUBLISHER, 1);
        $this->extAdminA = app(SiteUserProvider::class)->member($this->siteA, self::EXT_ADMIN, 1);
        $this->editorB = app(SiteUserProvider::class)->member($this->siteB, self::OTHER, 1);
        $this->adminA = app(SiteUserProvider::class)->member($this->siteA, self::ADMIN, 1);

        // Configure distinct C2 roles:
        // - Editor: panel, preview, read, write (NO publish!)
        // - Publisher: panel, preview, read, write, publish (NO extensions.disable!)
        // - ExtAdmin: panel, extensions.disable (NO publish, NO write!)
        $this->asAdminA(function (): void {
            $roles = app(RoleAdministration::class);

            $this->editorRoleId = $roles->create('content-editor', 'Content Editor');
            foreach (['panel', 'preview', 'read', 'write', 'field.title.read', 'field.title.write'] as $right) {
                $roles->setScope($this->editorRoleId, SitesModule::NODE, $right, Scope::Account);
            }
            $roles->assign($this->editorRoleId, $this->editorA);

            $this->publisherRoleId = $roles->create('site-publisher', 'Site Publisher');
            foreach (['panel', 'preview', 'read', 'write', 'publish', 'field.title.read', 'field.title.write'] as $right) {
                $roles->setScope($this->publisherRoleId, SitesModule::NODE, $right, Scope::Account);
            }
            $roles->assign($this->publisherRoleId, $this->publisherA);

            $this->extAdminRoleId = $roles->create('ext-admin', 'Extension Admin');
            foreach (['panel', 'extensions_disable'] as $right) {
                $roles->setScope($this->extAdminRoleId, SitesModule::NODE, $right, Scope::Account);
            }
            $roles->assign($this->extAdminRoleId, $this->extAdminA);
        });
    }

    protected function contentManifest(): ModuleManifest
    {
        return ModuleManifest::make('flexcms/content')->components([
            TextMediaDefinition::class,
            HeadingDefinition::class,
        ]);
    }

    protected function compileBlockRegistry(string $releaseId, string $outDir): BlockRegistry
    {
        $sources = [
            new BlockPackageSource(
                $this->contentManifest(),
                $this->repoRoot.'/packages/content',
                'FlexCMS\\Content\\Blocks\\',
            ),
            new BlockPackageSource(
                ModuleManifest::make('studio/pickup')->components([PickupDefinition::class]),
                $this->repoRoot.'/packages/studio-pickup',
                'Studio\\Pickup\\Blocks\\',
            ),
        ];

        if ($this->profile === 'store') {
            require_once $this->repoRoot.'/packages/storefront/blocks/OfferGrid/Definition.php';
            $sources[] = new BlockPackageSource(
                ModuleManifest::make('flexcms/storefront')->components([\FlexStore\Storefront\Blocks\OfferGrid\Definition::class]),
                $this->repoRoot.'/packages/storefront', 'FlexStore\\Storefront\\Blocks\\',
            );
        }

        $themeJson = json_decode((string) file_get_contents($this->repoRoot.'/profiles/theme.json'), true, flags: JSON_THROW_ON_ERROR);
        $workspaceJson = json_decode((string) file_get_contents($this->repoRoot.'/profiles/workspace.json'), true, flags: JSON_THROW_ON_ERROR);
        $themeplyDir = $this->repoRoot.'/tests/Fixtures/themeply/packages/css';

        $inputs = new ReleaseInputs(
            releaseId: $releaseId,
            baseRelease: 'b1',
            profile: $this->profile === 'store' ? 'store' : 'studio',
            sources: $sources,
            themes: [
                $this->repoRoot.'/themes/agency',
                $this->repoRoot.'/themes/showcase',
            ],
            projects: [
                's1' => $this->repoRoot.'/projects/s1',
                self::SITE_A => $this->repoRoot.'/projects/s1',
            ],
            allowedRoots: [
                $this->repoRoot.'/packages/content',
                $this->repoRoot.'/packages/studio-pickup',
                ...($this->profile === 'store' ? [$this->repoRoot.'/packages/storefront'] : []),
                $this->repoRoot.'/themes',
                $this->repoRoot.'/projects',
            ],
            cacheFile: $outDir.'/bootstrap/cache/flex-blocks.php',
            bladeCacheDir: $outDir.'/storage/framework/views',
            publicAssetsDir: $outDir.'/public/assets',
            themeply: [
                'commit' => $workspaceJson['themeon']['commit'],
                'lock' => $themeJson['lock'],
                'export' => './reset.css',
                'sourceSha256' => $themeJson['sha256'],
                'packageJsonPath' => $themeplyDir.'/package.json',
                'distDir' => $themeplyDir.'/dist',
                'variants' => $themeJson['variants'],
            ],
        );

        return (new CompileBlocks())->handle($inputs);
    }

    protected function resolveSite(string $host): SiteScope
    {
        $request = Request::create('https://'.$host.'.test/');
        app()->instance('request', $request);

        return app(ResolveSite::class)->handle(SiteInput::http($request));
    }

    protected function sessionAs(SiteUser $user): void
    {
        $this->withSession([auth()->guard()->getName() => $user->getAuthIdentifier()]);
    }

    protected function asPublisherA(\Closure $work): mixed
    {
        auth()->guard()->setUser($this->publisherA);

        return app(SiteExecution::class)->run($this->siteA, Viewer::authenticated($this->siteA), $work);
    }

    protected function asEditorA(\Closure $work): mixed
    {
        auth()->guard()->setUser($this->editorA);

        return app(SiteExecution::class)->run($this->siteA, Viewer::authenticated($this->siteA), $work);
    }

    protected function asExtAdminA(\Closure $work): mixed
    {
        auth()->guard()->setUser($this->extAdminA);

        return app(SiteExecution::class)->run($this->siteA, Viewer::authenticated($this->siteA), $work);
    }

    protected function asAdminA(\Closure $work): mixed
    {
        auth()->guard()->setUser($this->adminA);

        return app(SiteExecution::class)->run($this->siteA, Viewer::authenticated($this->siteA), $work);
    }

    protected function asEditorB(\Closure $work): mixed
    {
        auth()->guard()->setUser($this->editorB);

        return app(SiteExecution::class)->run($this->siteB, Viewer::authenticated($this->siteB), $work);
    }

    protected function asGuestA(\Closure $work): mixed
    {
        auth()->guard()->forgetUser();

        return app(PublicExecution::class)->run($this->siteA, Viewer::guest(), PublicAction::Read, $work);
    }

    protected function asGuestB(\Closure $work): mixed
    {
        auth()->guard()->forgetUser();

        return app(PublicExecution::class)->run($this->siteB, Viewer::guest(), PublicAction::Read, $work);
    }

    /**
     * Generates a real 1920x1280 JPEG via ext-gd (no mocks!).
     */
    protected function generateRealJpeg(int $width = 1920, int $height = 1280): string
    {
        $img = imagecreatetruecolor($width, $height);
        self::assertNotFalse($img);
        $bg = imagecolorallocate($img, 36, 98, 165);
        $fg = imagecolorallocate($img, 240, 210, 60);
        imagefilledrectangle($img, 0, 0, $width - 1, $height - 1, $bg);
        imagefilledrectangle($img, 120, 120, $width - 120, $height - 120, $fg);
        ob_start();
        imagejpeg($img, null, 85);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);
        self::assertNotEmpty($bytes);

        return $bytes;
    }

    /**
     * Uploads a real JPEG via T10 StoreSource -> AllowPublication -> PrepareGrant on siteA.
     *
     * @return array{source: SourceRef, grant: PreparedGrant, jpeg: string}
     */
    protected function prepareRealGdGrant(
        string $uploadId = 'upload-f7',
        string $useId = 'use-delivery-intro-2',
        string $consumer = self::CONSUMER_DELIVERY,
        string $instance = 'intro-2',
        string $slot = 'image',
        ?SourceRef $existingSource = null,
    ): array {
        $jpeg = $this->generateRealJpeg(1920, 1280);
        /** @var array{source: SourceRef, grant: PreparedGrant} $res */
        $res = $this->asPublisherA(function () use ($uploadId, $useId, $consumer, $instance, $slot, $existingSource, $jpeg): array {
            $viewer = Viewer::authenticated($this->siteA);
            $source = $existingSource ?? app(StoreSource::class)->handle(
                $this->siteA,
                $viewer,
                new SourceUpload($uploadId, 'attachment', 'sign.jpg', $jpeg),
            );
            $conversionRef = app(AllowPublication::class)->handle($this->siteA, $viewer, $source);
            $grant = app(PrepareGrant::class)->handle(
                $this->siteA,
                $viewer,
                new ImageUse(
                    source: $source,
                    conversion: $conversionRef,
                    consumer: $consumer,
                    revision: 1,
                    useId: $useId,
                    instance: $instance,
                    slot: $slot,
                ),
            );

            return ['source' => $source, 'grant' => $grant];
        });

        return $res + ['jpeg' => $jpeg];
    }

    /**
     * Seeds Studio Pickup city & points on siteA and returns a real prepared RecordSnapshot.
     */
    protected function seedPickupPointsAndPrepareSnapshot(int $count = 12): RecordSnapshot
    {
        DB::table('cst_cities')->insert([
            'installation_id' => $this->siteA->installationId,
            'site_id' => $this->siteA->siteId,
            'id' => 'c1',
            'locale' => 'ru',
            'title' => 'Москва',
            'version' => 1,
        ]);

        for ($i = 1; $i <= $count; ++$i) {
            $id = sprintf('info%02d', $i);
            DB::table('cst_pickup_points')->insert([
                'installation_id' => $this->siteA->installationId,
                'site_id' => $this->siteA->siteId,
                'id' => $id,
                'locale' => 'ru',
                'version' => 1,
                'title' => $i === 1 ? 'Пункт на площади' : "Пункт выдачи #{$i}",
                'address' => $i === 1 ? 'Тестовая площадь, 1' : "Улица Тестовая, {$i}",
                'city_id' => 'c1',
                'hours_text' => '10:00–20:00',
                'district' => 'Северный',
            ]);
        }

        return $this->asPublisherA(function (): RecordSnapshot {
            return app(PreparePointSnapshot::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                new CollectionKey(cityId: 'c1', limit: 12, afterId: null, schemaVersion: 2),
                'r7',
            );
        });
    }

    /**
     * Seeds standard J2/J3 baseline nodes and seals initial revisions:
     * delivery/r1 (r7), promo/r1 (r2), weekly/w1 (limit=6), main-menu/m1 -> delivery.
     *
     * @return array{delivery: int, promo: int, weekly: int, menu: int}
     */
    protected function seedBaselineRevisions(): array
    {
        $rows = new DocumentRows();
        $rows->createNode($this->siteA, 'delivery', NodeKind::Page);
        $rows->createNode($this->siteA, 'promo', NodeKind::Page);
        $rows->createNode($this->siteA, 'weekly', NodeKind::Section);
        $rows->createNode($this->siteA, 'main-menu', NodeKind::Menu);

        $weeklyRev = $this->sealDocument(
            'weekly',
            NodeKind::Section,
            new SectionBody(['limit' => 6]),
        );

        $deliveryRev = $this->sealDocument(
            'delivery',
            NodeKind::Page,
            new PageBody(
                parentId: null,
                slug: 'delivery',
                seo: ['title' => 'Выдача', 'index' => true],
                slots: [
                    'main' => new Slot('main', [
                        new Placement(
                            instance: 'intro-2',
                            type: 'core.text-media',
                            schemaVersion: 1,
                            variant: 'default',
                            overrides: ['heading' => 'Выдача', 'text' => 'Как найти пункт'],
                        ),
                        new Placement(
                            instance: 'front-7',
                            type: 'studio.pickup-points',
                            schemaVersion: 1,
                            variant: 'default',
                            preset: 'weekly',
                            overrides: ['collection' => 'city', 'limit' => 4],
                        ),
                    ]),
                ],
            ),
            sharedSections: ['weekly' => ['limit' => 6]],
        );

        $promoRev = $this->sealDocument(
            'promo',
            NodeKind::Page,
            new PageBody(
                parentId: null,
                slug: 'promo',
                seo: ['title' => 'Где получить', 'index' => true],
                slots: [
                    'main' => new Slot('main', [
                        new Placement(
                            instance: 'promo-2',
                            type: 'studio.pickup-points',
                            schemaVersion: 1,
                            variant: 'compact',
                            preset: 'weekly',
                            overrides: ['collection' => 'city'],
                        ),
                    ]),
                ],
            ),
            sharedSections: ['weekly' => ['limit' => 6]],
        );

        $menuRev = $this->sealDocument(
            'main-menu',
            NodeKind::Menu,
            new MenuBody([new InternalLink('Выдача', 'delivery')]),
        );

        return [
            'delivery' => $deliveryRev->revision,
            'promo' => $promoRev->revision,
            'weekly' => $weeklyRev->revision,
            'menu' => $menuRev->revision,
        ];
    }

    /**
     * Saves a draft directly and seals it through real T09 SealRevision so cms_revisions + cms_references are atomic!
     *
     * @param array<string, array<string, mixed>> $sharedSections
     */
    protected function sealDocument(
        string $nodeId,
        NodeKind $kind,
        PageBody|SectionBody|MenuBody $body,
        string $locale = 'ru',
        array $sharedSections = [],
    ): RevisionKey {
        return $this->asPublisherA(function () use ($nodeId, $kind, $body, $locale, $sharedSections): RevisionKey {
            $rows = new DocumentRows();
            $rows->createNode($this->siteA, $nodeId, $kind);
            $docKey = new DocumentKey($this->siteA, $nodeId, $locale);
            $existing = $rows->readDraft($this->siteA, $docKey);
            $nextVer = $existing !== null ? $existing->version + 1 : 1;
            $expectedVer = $existing !== null ? $existing->version : 0;

            $draft = new DraftDocument(
                format: 1,
                schemaVersion: 1,
                kind: $kind,
                key: $docKey,
                version: $nextVer,
                baseRevision: null,
                body: $body,
            );
            $opKey = 'seed-'.bin2hex(random_bytes(8));
            $hash = $draft->canonicalHash();
            $rows->save(
                $this->siteA,
                $draft,
                new \FlexCMS\Content\Editing\DraftReceipt(
                    nodeId: $nodeId,
                    locale: $locale,
                    version: $nextVer,
                    baseRevision: null,
                    operationKey: $opKey,
                    inputHash: $hash,
                    documentHash: $hash,
                    replayed: false,
                ),
                $this->publisherA->principalId(),
                $expectedVer,
            );

            return app(SealRevision::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                new SealRequest($nodeId, $locale, $nextVer),
                sharedSections: $sharedSections,
            );
        });
    }

    /**
     * Saves a draft and seals it through real T09 SealRevision as a specific author (for Scope::Own testing, T11-R1-03).
     *
     * @param array<string, array<string, mixed>> $sharedSections
     */
    protected function sealDocumentAs(
        SiteUser $author,
        string $nodeId,
        NodeKind $kind,
        PageBody|SectionBody|MenuBody $body,
        string $locale = 'ru',
        array $sharedSections = [],
    ): RevisionKey {
        auth()->guard()->setUser($author);

        return app(SiteExecution::class)->run($this->siteA, Viewer::authenticated($this->siteA), function () use ($author, $nodeId, $kind, $body, $locale, $sharedSections): RevisionKey {
            $rows = new DocumentRows();
            $rows->createNode($this->siteA, $nodeId, $kind);
            $docKey = new DocumentKey($this->siteA, $nodeId, $locale);
            $existing = $rows->readDraft($this->siteA, $docKey);
            $nextVer = $existing !== null ? $existing->version + 1 : 1;
            $expectedVer = $existing !== null ? $existing->version : 0;

            $draft = new DraftDocument(
                format: 1,
                schemaVersion: 1,
                kind: $kind,
                key: $docKey,
                version: $nextVer,
                baseRevision: null,
                body: $body,
            );
            $opKey = 'seed-'.bin2hex(random_bytes(8));
            $hash = $draft->canonicalHash();
            $rows->save(
                $this->siteA,
                $draft,
                new \FlexCMS\Content\Editing\DraftReceipt(
                    nodeId: $nodeId,
                    locale: $locale,
                    version: $nextVer,
                    baseRevision: null,
                    operationKey: $opKey,
                    inputHash: $hash,
                    documentHash: $hash,
                    replayed: false,
                ),
                $author->principalId(),
                $expectedVer,
            );

            return app(SealRevision::class)->handle(
                $this->siteA,
                Viewer::authenticated($this->siteA),
                new SealRequest($nodeId, $locale, $nextVer),
                sharedSections: $sharedSections,
            );
        });
    }

    /**
     * Appends structured machine-verifiable protocol records to T11_PROTOCOL_DIR/protocol-{profile}.json (T11-R1-16).
     *
     * @param array<string, mixed> $record
     */
    protected function recordProtocol(string $section, array $record): void
    {
        $dir = (string) (getenv('T11_PROTOCOL_DIR') ?: '');
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        $file = rtrim($dir, '/').'/protocol-'.$this->profile.'.json';
        $data = is_file($file)
            ? json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)
            : [
                'task' => 'T11',
                'round' => (string) (getenv('T11_PROTOCOL_ROUND') ?: 'T11 rev2 Fix R2'),
                'profile' => $this->profile,
                'candidateSha' => (string) (getenv('CANDIDATE_SHA') ?: ''),
                'phpVersion' => PHP_VERSION,
                'sections' => [],
            ];
        $data['sections'][$section] = $record;
        file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Persists a full HTML page snapshot to T11_PROTOCOL_DIR/snapshots/{profile}/{name}.html (T11-R1-16.3)
     * and returns its relative path, byte length, and SHA-256 digest.
     *
     * @return array{file: string, bytes: int, sha256: string}
     */
    protected function saveProtocolSnapshot(string $name, string $html): array
    {
        $safe = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $name) ?: 'snapshot';
        $relative = 'snapshots/'.$this->profile.'/'.$safe.'.html';
        $dir = (string) (getenv('T11_PROTOCOL_DIR') ?: '');
        if ($dir !== '' && is_dir($dir)) {
            $snapDir = rtrim($dir, '/').'/snapshots/'.$this->profile;
            if (!is_dir($snapDir)) {
                mkdir($snapDir, 0755, true);
            }
            file_put_contents($snapDir.'/'.$safe.'.html', $html);
        }

        return [
            'file' => $relative,
            'bytes' => strlen($html),
            'sha256' => hash('sha256', $html),
        ];
    }

    /**
     * Extracts per-generation N09 index traversal audit metadata (graphPin/srcDigest/idxDigest/parity) (T11-R1-16.3).
     *
     * @return array<string, mixed>
     */
    protected function extractImpactAudit(PublicationCandidate $cand, ?PublicationReceipt $receipt = null): array
    {
        if ($receipt !== null) {
            return $this->extractImpactAuditFromReport($cand->impact, $receipt, $cand->changeSet->purpose);
        }

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $cand->impact->graphPin);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $cand->impact->srcDigest);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $cand->impact->idxDigest);
        self::assertSame($cand->impact->srcDigest, $cand->impact->idxDigest);
        self::assertSame('matched', $cand->impact->parity);

        return [
            'generation' => $cand->manifest->generation,
            'baseGeneration' => $cand->baseGeneration,
            'operationKey' => null,
            'purpose' => $cand->changeSet->purpose,
            'manifestHash' => $cand->manifest->manifestHash,
            'impactHash' => $cand->impact->impactHash,
            'graphPin' => $cand->impact->graphPin,
            'srcDigest' => $cand->impact->srcDigest,
            'idxDigest' => $cand->impact->idxDigest,
            'srcEdgeCount' => $cand->impact->srcEdgeCount,
            'idxEdgeCount' => $cand->impact->idxEdgeCount,
            'coveredPairs' => $cand->impact->coveredPairs,
            'parity' => $cand->impact->parity,
        ];
    }

    /**
     * Extracts verified per-generation N09 index traversal audit metadata directly from a real ImpactReport + Receipt (T11-R1-16.3).
     *
     * @return array<string, mixed>
     */
    protected function extractImpactAuditFromReport(
        ImpactReport $impact,
        PublicationReceipt $receipt,
        string $purpose = 'publish',
    ): array {
        self::assertNotSame('', $receipt->operationKey);
        self::assertSame($receipt->impactHash, $impact->impactHash, "ImpactReport impactHash must match committed receipt for {$receipt->operationKey}");
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $impact->graphPin);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $impact->srcDigest);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $impact->idxDigest);
        self::assertSame($impact->srcDigest, $impact->idxDigest);
        self::assertSame('matched', $impact->parity);

        return [
            'generation' => $receipt->generation,
            'baseGeneration' => $receipt->baseGeneration,
            'operationKey' => $receipt->operationKey,
            'purpose' => $purpose,
            'manifestHash' => $receipt->manifestHash,
            'impactHash' => $impact->impactHash,
            'graphPin' => $impact->graphPin,
            'srcDigest' => $impact->srcDigest,
            'idxDigest' => $impact->idxDigest,
            'srcEdgeCount' => $impact->srcEdgeCount,
            'idxEdgeCount' => $impact->idxEdgeCount,
            'coveredPairs' => $impact->coveredPairs,
            'parity' => $impact->parity,
        ];
    }

    /**
     * Full DB + tickets + context snapshot for state-unchanged assertions on negative probes.
     *
     * @return array<string, mixed>
     */
    protected function dbSnapshot(): array
    {
        $data = [];
        foreach ([
            'pub_generations',
            'pub_heads',
            'pub_routes',
            'sys_outbox_messages',
            'sys_audit_log',
            'cms_nodes',
            'cms_revisions',
            'cms_drafts',
            'cms_references',
            'mga_sources',
            'mga_grants',
        ] as $table) {
            $rows = DB::table($table)->get()->map(static fn ($row): string => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $data[$table] = hash('sha256', implode("\n", $rows));
        }

        $this->assertCleanScopeTickets();

        $data['context'] = [
            app()->bound(SiteScope::class),
            app()->bound(Viewer::class),
            app()->bound('sites.data'),
            DB::transactionLevel(),
        ];

        return $data;
    }

    /** @return list<string> */
    protected function assertCleanScopeTickets(): array
    {
        $pending = DB::connection('control')->table('corex_scope_tickets')
            ->whereIn('state', ['outstanding', 'unknown', 'conflicting'])
            ->get(['kind', 'state'])
            ->all();
        self::assertSame([], $pending, 'Expected zero unclosed/pending/unknown/conflicting corex_scope_tickets');

        return DB::connection('control')->table('corex_scope_tickets')
            ->where('kind', 'local-write')
            ->orderBy('ticket_id')
            ->pluck('state')
            ->all();
    }

    /**
     * Reads rows from a fresh independent PostgreSQL connection verifying a distinct backend PID.
     *
     * @param array<string, mixed> $where
     * @return array{pid: int, mainPid: int, rows: list<array<string, mixed>>}
     */
    protected function readInFreshConnection(string $table, array $where = []): array
    {
        $mainPid = (int) DB::connection('pgsql')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        DB::purge('t11_observer');
        config(['database.connections.t11_observer' => config('database.connections.pgsql')]);
        $obs = DB::connection('t11_observer');
        try {
            $obsPid = (int) $obs->selectOne('SELECT pg_backend_pid() AS pid')->pid;
            self::assertNotSame($mainPid, $obsPid, 'Observer must use a distinct PostgreSQL backend PID');

            $q = $obs->table($table);
            foreach ($where as $col => $val) {
                $q->where($col, $val);
            }

            return [
                'pid' => $obsPid,
                'mainPid' => $mainPid,
                'rows' => $q->get()->map(static fn ($r): array => (array) $r)->all(),
            ];
        } finally {
            DB::purge('t11_observer');
        }
    }
}

final class PublicationTestJournal implements RestrictionJournal
{
    public bool $available = true;
    public bool $failEpoch = false;

    public function __construct(public string $epoch) {}

    public function permits(SiteScope $site, string $fileId, ?string $useId): bool
    {
        if (!$this->available || $this->failEpoch || $site->physical->restoreEpoch !== $this->epoch) {
            return false;
        }
        $targets = array_values(array_filter([
            $fileId,
            'source:'.$fileId,
            $useId,
            $useId !== null ? 'use:'.$useId : null,
        ]));

        return !DB::connection('control')->table('test_t11_restrictions')
            ->where('installation_id', $site->installationId)
            ->where(static fn ($q) => $q->where('site_id', $site->siteId)->orWhereNull('site_id'))
            ->whereIn('target', $targets)
            ->exists();
    }

    public function intent(SiteScope $site, string $changeId, string $target): int
    {
        if (!$this->available) {
            throw new \FlexCMS\Sites\Denied('journal_unavailable', 503);
        }
        $table = DB::connection('control')->table('test_t11_restrictions');
        $existing = $table->where('installation_id', $site->installationId)
            ->where('change_id', $changeId)
            ->where('stage', 'intent')
            ->first();
        if ($existing !== null) {
            if ($existing->site_id !== $site->siteId || $existing->target !== $target) {
                throw new \FlexCMS\Sites\Denied('journal_conflict', 409);
            }

            return (int) $existing->position;
        }

        return (int) $table->insertGetId([
            'installation_id' => $site->installationId,
            'site_id' => $site->siteId,
            'change_id' => $changeId,
            'target' => $target,
            'stage' => 'intent',
        ], 'position');
    }

    public function confirmed(SiteScope $site, string $changeId, string $target, int $position): bool
    {
        return DB::connection('control')->table('test_t11_restrictions')
            ->where('installation_id', $site->installationId)
            ->where('site_id', $site->siteId)
            ->where('change_id', $changeId)
            ->where('target', $target)
            ->where('stage', 'confirmed')
            ->exists();
    }

    public function confirm(SiteScope $site, string $changeId, string $target, int $position): void
    {
        DB::connection('control')->table('test_t11_restrictions')->insertOrIgnore([
            'installation_id' => $site->installationId,
            'site_id' => $site->siteId,
            'change_id' => $changeId,
            'target' => $target,
            'stage' => 'confirmed',
        ]);
    }
}
