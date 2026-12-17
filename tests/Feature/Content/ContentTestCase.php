<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use CoreX\Access\Enums\Scope;
use CoreX\Access\Roles\RoleAdministration;
use CoreX\Context\Contracts\PhysicalBindingVerifier;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Data\PhysicalBinding;
use CoreX\Context\Exceptions\ScopeContextMismatch;
use CoreX\Context\Laravel\DatabaseScopeControl;
use FlexCMS\Content\Blocks\TextMedia\Definition as TextMediaDefinition;
use FlexCMS\Content\ContentModule;
use FlexCMS\Content\ContentServiceProvider;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\MenuBody;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Content\Schema\ContentSchemaManifest;
use FlexCMS\Delivery\Schema\ApplySchema;
use FlexCMS\Delivery\Schema\CompareSchema;
use FlexCMS\Delivery\Schema\DisposableDatabaseGuard;
use FlexCMS\Delivery\Schema\PlanSchema;
use FlexCMS\Delivery\Schema\SchemaCatalogSnapshot;
use FlexCMS\Delivery\Schema\SchemaPolicy;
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
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Packman\Schema\Contracts\Migration\ModuleMigrationBoundary;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSets;
use RuntimeException;
use Studio\Pickup\Blocks\PickupPoints\Definition as PickupDefinition;
use Studio\Pickup\Queries\RecordSnapshot;

require_once dirname(__DIR__, 3).'/packages/content/src/autoload.php';
require_once dirname(__DIR__, 3).'/packages/studio-pickup/src/autoload.php';
require_once dirname(__DIR__, 3).'/packages/render/autoload.php';
if (is_file(getcwd().'/packages/delivery/src/Schema/autoload.php')) {
    require_once getcwd().'/packages/delivery/src/Schema/autoload.php';
} else {
    require_once dirname(__DIR__, 3).'/packages/delivery/src/Schema/autoload.php';
}

abstract class ContentTestCase extends TestCase
{
    protected const string INSTALL = '00000000-0000-7000-8000-000000000001';
    protected const string ACCOUNT = '00000000-0000-7000-8000-000000000002';
    protected const string EDITOR = '00000000-0000-7000-8000-000000000003';
    protected const string ADMIN = '00000000-0000-7000-8000-000000000004';
    protected const string OTHER = '00000000-0000-7000-8000-000000000005';
    protected const string SITE_A = '00000000-0000-7000-8000-000000000006';
    protected const string SITE_B = '00000000-0000-7000-8000-000000000007';

    protected string $repoRoot;
    protected string $profile;
    protected string $topology = '';
    protected string $workDir = '';
    protected string $workMarker = '';
    protected SiteScope $siteA;
    protected SiteScope $siteB;
    protected SiteUser $editorA;
    protected SiteUser $editorB;
    protected SiteUser $adminA;
    protected string $editorRoleId;
    protected DisposableDatabaseGuard $guard;
    protected ContentSchemaManifest $contentManifest;
    protected BlockRegistry $registry;
    /** @var array<string, mixed> */
    protected array $schemaMap = [];
    /** @var array<string, array<string, mixed>> */
    private static array $schemaMapCache = [];

    public function createApplication(): Application
    {
        /** @var Application $app */
        $app = require getcwd().'/bootstrap/app.php';
        $this->traitsUsedByTest = class_uses_recursive(static::class);
        $app->booting(static function () use ($app): void {
            $app->register(ContentServiceProvider::class);
        });
        $app->make(Kernel::class)->bootstrap();
        if (!is_string($app['config']->get('app.key')) || $app['config']->get('app.key') === '') {
            $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('t', 32)));
        }

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = dirname(__DIR__, 3);
        $this->profile = (string) (getenv('PROFILE') ?: 'cms');
        $this->guard = DisposableDatabaseGuard::fromEnvironment();
        $this->contentManifest = ContentSchemaManifest::load($this->repoRoot);

        $builtMap = getcwd().'/profiles/schema-map.json';
        $mapPath = is_file($builtMap) ? $builtMap : $this->repoRoot.'/profiles/schema-map.json';
        if (!isset(self::$schemaMapCache[$mapPath])) {
            self::$schemaMapCache[$mapPath] = json_decode((string) file_get_contents($mapPath), true, flags: JSON_THROW_ON_ERROR);
        }
        $this->schemaMap = self::$schemaMapCache[$mapPath];

        $this->workDir = sys_get_temp_dir().'/t09-work-'.bin2hex(random_bytes(6));
        mkdir($this->workDir, 0755, true);
        $this->workMarker = bin2hex(random_bytes(16));
        file_put_contents($this->workDir.'/.t09-disposable', $this->workMarker);

        $this->bootstrapCoreAndContentSchema();
        $this->provisionSitesAndRoles();
        $this->registry = $this->compileBlockRegistry('b1-studio-1', $this->workDir.'/release-b1-studio-1');
        $this->app->instance(BlockRegistry::class, $this->registry);
    }

    protected function tearDown(): void
    {
        if ($this->topology !== '' && is_file($this->topology)) {
            @unlink($this->topology);
            putenv('SITES_TOPOLOGY');
        }
        if ($this->workDir !== '' && is_dir($this->workDir)) {
            $this->disposeWorkDir($this->workDir, $this->workMarker);
        }
        parent::tearDown();
    }

    protected function disposeWorkDir(string $dir, string $token): void
    {
        $real = realpath($dir);
        $markerFile = $dir.'/.t09-disposable';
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

    protected function bootstrapCoreAndContentSchema(): void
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

        $this->applyContentSchemaSet();
    }

    /**
     * Applies `flexcms/content:tenant` through REAL T02 PlanSchema + ApplySchema + CompareSchema
     * using ONLY pinned `packages/content/schema-map.json`.
     *
     * @return array{report: \FlexCMS\Delivery\Schema\SchemaReport, snapshot: SchemaCatalogSnapshot}
     */
    protected function applyContentSchemaSet(?ContentSchemaManifest $manifestOverride = null): array
    {
        $manifest = $manifestOverride ?? $this->contentManifest;
        $database = (string) getenv('DB_DATABASE');
        $profileSpec = $this->schemaMap['profiles'][$this->profile];
        $allowed = [...array_values($profileSpec['connections']['app']['allowedSetIds']), $manifest->setId()];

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
            ContentModule::PACKAGE => $manifest->trustedRoot(),
        ];
        if ($this->profile === 'store') {
            foreach (['commerz', 'commerz-catalog', 'commerz-inventory', 'commerz-pricing', 'commerz-sales', 'commerz-shipping'] as $pkg) {
                $trustedRoots['axiomasoft/'.$pkg] = $vendor.'/axiomasoft/'.$pkg;
            }
            $trustedRoots['flexcms/storefront'] = $this->app->basePath('packages/storefront');
        }

        $ownerPrefixes = $profileSpec['ownerPrefixes'];
        $ownerPrefixes[ContentModule::PACKAGE] = ContentModule::PREFIX;
        $packagePrefixes = $profileSpec['packageTablePrefixes'];
        $packagePrefixes[ContentModule::PACKAGE] = ['cms_'];

        $expectedSets = $manifest->buildExpectedSets($this->schemaMap, $this->profile, 1);
        $expectedCatalog = $manifest->buildExpectedCatalog($this->schemaMap, $this->profile, 1, 'pgsql', $database);

        /** @var DatabaseManager $dbm */
        $dbm = $this->app->make(DatabaseManager::class);
        /** @var SchemaMigrator $migrator */
        $migrator = $this->app->make(SchemaMigrator::class);
        /** @var SchemaSets $sets */
        $sets = $this->app->make(SchemaSets::class);
        $compare = new CompareSchema($dbm, $migrator);

        $intermediateCatalogs = [];
        foreach ($profileSpec['connections']['app']['intermediateCatalogs'] as $prefixKey => $digest) {
            $baseline = $this->schemaMap['catalogBaselines'][$digest] ?? null;
            if (is_array($baseline)) {
                $intermediateCatalogs[$prefixKey] = SchemaCatalogSnapshot::fromNormalizedArray($baseline, 'pgsql', $database);
            }
        }

        $policy = new SchemaPolicy(
            releaseId: 't09-'.$this->profile.'-v1',
            profile: $this->profile,
            expectedDatabase: $database,
            allowedSetIds: $allowed,
            trustedRoots: $trustedRoots,
            ownerPrefixes: $ownerPrefixes,
            packageTablePrefixes: $packagePrefixes,
            expectedCatalog: $expectedCatalog,
            previousCatalog: $compare->captureSnapshot('pgsql', 'public'),
            enforceCompatibleExpansionOnly: true,
            expectedSets: $expectedSets,
            intermediateCatalogs: $intermediateCatalogs,
        );

        $planner = new PlanSchema(
            sets: $sets,
            config: $this->app->make(ConfigRepository::class),
            migrator: $this->app->make('migrator'),
            policy: $policy,
            moduleBoundaryAvailable: $this->app->bound(ModuleMigrationBoundary::class),
        );

        $plan = $planner->handle($allowed, 'pgsql');
        $applier = new ApplySchema($dbm, $migrator, $compare);
        $report = $applier->handle($plan);

        return [
            'report' => $report,
            'snapshot' => $report->diff->snapshot,
        ];
    }

    protected function provisionSitesAndRoles(): void
    {
        $this->topology = (string) tempnam(sys_get_temp_dir(), 't09-sites-');
        putenv('SITES_TOPOLOGY='.$this->topology);
        $channels = [];
        if ($this->profile === 'store') {
            foreach ([self::SITE_A, self::SITE_B] as $site) {
                $channels[$site] = ['storeId' => $site, 'sellerId' => self::ACCOUNT, 'channel' => 'web'];
            }
        }
        file_put_contents($this->topology, json_encode([
            'deployment' => 't09',
            'installation' => self::INSTALL,
            'appCluster' => (string) getenv('T09_APP_CLUSTER'),
            'controlCluster' => (string) getenv('T09_CONTROL_CLUSTER'),
            'appDatabase' => (string) getenv('DB_DATABASE'),
            'controlDatabase' => (string) getenv('DB_CONTROL_DATABASE'),
            'appRecovery' => 'app-volume',
            'controlRecovery' => 'control-volume',
            'channels' => $channels,
        ], JSON_THROW_ON_ERROR));

        $binding = new PhysicalBinding('t09', 'primary', 1, 'first', bin2hex(random_bytes(32)));
        DB::table('dlv_installations')->insert([
            'installation_id' => self::INSTALL,
            'activation_id' => self::INSTALL,
            'account_id' => self::ACCOUNT,
            'profile' => $this->profile,
            'deployment_id' => 't09',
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
                'locale' => 'en',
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
            ['site' => self::SITE_A, 'subject' => self::EDITOR, 'pass' => 'cred-a'],
            ['site' => self::SITE_B, 'subject' => self::OTHER, 'pass' => 'cred-b'],
        ] as $u) {
            DB::table('sit_users')->insert([
                'installation_id' => self::INSTALL,
                'site_id' => $u['site'],
                'subject_id' => $u['subject'],
                'login_key' => 'editor',
                'password_hash' => bcrypt($u['pass'], ['rounds' => 4]),
            ]);
        }

        $this->siteB = $this->resolveSite('b');
        $this->siteA = $this->resolveSite('a');
        $this->editorA = app(SiteUserProvider::class)->member($this->siteA, self::EDITOR, 1);
        $this->editorB = app(SiteUserProvider::class)->member($this->siteB, self::OTHER, 1);
        $this->adminA = app(SiteUserProvider::class)->member($this->siteA, self::ADMIN, 1);

        // Assign editor role rights (preview, read, write, seal, section.write — NEVER publish!).
        auth()->guard()->setUser($this->editorA);
        $this->asStaffA(function (): void {
            $roles = app(RoleAdministration::class);
            $this->editorRoleId = $roles->create('content-editor', 'Content Editor');
            foreach (['panel', 'preview', 'read', 'write'] as $right) {
                $roles->setScope($this->editorRoleId, SitesModule::NODE, $right, Scope::Account);
            }
            $roles->assign($this->editorRoleId, $this->editorA);
        });
    }

    protected function compileBlockRegistry(string $releaseId, string $outDir): BlockRegistry
    {
        $sources = [
            new BlockPackageSource(
                ModuleManifest::make('flexcms/content')->components([TextMediaDefinition::class]),
                $this->repoRoot.'/packages/content',
                'FlexCMS\\Content\\Blocks\\',
            ),
            new BlockPackageSource(
                ModuleManifest::make('studio/pickup')->components([PickupDefinition::class]),
                $this->repoRoot.'/packages/studio-pickup',
                'Studio\\Pickup\\Blocks\\',
            ),
        ];

        $themeJson = json_decode((string) file_get_contents($this->repoRoot.'/profiles/theme.json'), true, flags: JSON_THROW_ON_ERROR);
        $workspaceJson = json_decode((string) file_get_contents($this->repoRoot.'/profiles/workspace.json'), true, flags: JSON_THROW_ON_ERROR);
        $themeplyDir = $this->repoRoot.'/tests/Fixtures/themeply/packages/css';

        $inputs = new ReleaseInputs(
            releaseId: $releaseId,
            baseRelease: 'b1',
            profile: 'studio',
            sources: $sources,
            themes: [
                $this->repoRoot.'/themes/agency',
                $this->repoRoot.'/themes/showcase',
            ],
            projects: [
                's1' => $this->repoRoot.'/projects/s1',
            ],
            allowedRoots: [
                $this->repoRoot.'/packages/content',
                $this->repoRoot.'/packages/studio-pickup',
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

    protected function asStaffA(\Closure $work): mixed
    {
        auth()->guard()->setUser($this->editorA);

        return app(SiteExecution::class)->run($this->siteA, Viewer::authenticated($this->siteA), $work);
    }

    protected function asStaffB(\Closure $work): mixed
    {
        auth()->guard()->setUser($this->editorB);

        return app(SiteExecution::class)->run($this->siteB, Viewer::authenticated($this->siteB), $work);
    }

    protected function asAdminA(\Closure $work): mixed
    {
        auth()->guard()->setUser($this->adminA);

        return app(SiteExecution::class)->run($this->siteA, Viewer::authenticated($this->siteA), $work);
    }

    protected function asGuestA(\Closure $work): mixed
    {
        auth()->guard()->forgetUser();

        return app(PublicExecution::class)->run($this->siteA, Viewer::guest(), PublicAction::Read, $work);
    }

    protected function makePickupSnapshotFixture(SiteScope $scope): RecordSnapshot
    {
        $raw = json_decode(
            (string) file_get_contents($this->repoRoot.'/packages/studio-pickup/tests/Fixtures/v1/snapshot-r7.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        return RecordSnapshot::fromFixtureArray($scope, $raw);
    }

    protected function loadFixtureDocument(SiteScope $scope, string $fixtureRelPath, NodeKind $kind, int $draftVersion = 1, ?int $baseRevision = null): DraftDocument
    {
        $raw = json_decode(
            (string) file_get_contents($this->repoRoot.'/plan/examples/blocks/fixtures/documents/'.$fixtureRelPath),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        return DraftDocument::fromEnvelopeArray(
            scope: $scope,
            kind: $kind,
            data: $raw,
            version: $draftVersion,
            baseRevision: $baseRevision,
            expectedSiteAlias: 's1',
        );
    }

    protected function seedStandardNodes(SiteScope $scope): void
    {
        $rows = new DocumentRows();
        $rows->createNode($scope, 'delivery', NodeKind::Page);
        $rows->createNode($scope, 'promo', NodeKind::Page);
        $rows->createNode($scope, 'weekly', NodeKind::Section);
        $rows->createNode($scope, 'main-menu', NodeKind::Menu);
    }

    /**
     * Full DB + tickets + context snapshot for state-unchanged assertions on negative probes.
     *
     * @return array<string, mixed>
     */
    protected function dbSnapshot(): array
    {
        $data = [];
        foreach (['cms_nodes', 'cms_revisions', 'cms_drafts', 'cms_references',
            'sit_sites', 'sit_users', 'aut_roles', 'aut_role_matrix', 'aut_role_assignments'] as $table) {
            $rows = DB::table($table)->get()->map(static fn ($row): string => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $data[$table] = hash('sha256', implode("\n", $rows));
        }

        $pending = DB::connection('control')->table('corex_scope_tickets')
            ->whereIn('state', ['outstanding', 'unknown', 'conflicting'])
            ->get(['kind', 'state'])
            ->all();
        self::assertSame([], $pending, 'Zero pending/unknown/conflicting corex_scope_tickets expected');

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
        self::assertSame([], $pending, 'Expected zero pending corex_scope_tickets');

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
     * @return list<array<string, mixed>>
     */
    protected function readRowsInFreshConnection(string $table, array $where): array
    {
        $mainPid = (int) DB::connection('pgsql')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        DB::purge('t09_observer');
        config(['database.connections.t09_observer' => config('database.connections.pgsql')]);
        $obs = DB::connection('t09_observer');
        try {
            $obsPid = (int) $obs->selectOne('SELECT pg_backend_pid() AS pid')->pid;
            self::assertNotSame($mainPid, $obsPid, 'Observer must use a distinct PostgreSQL backend PID');

            $q = $obs->table($table);
            foreach ($where as $col => $val) {
                $q->where($col, $val);
            }

            return $q->get()->map(static fn ($r): array => (array) $r)->all();
        } finally {
            DB::purge('t09_observer');
        }
    }

    protected function assertEpochCloseDrainReopen(): void
    {
        $control = app(DatabaseScopeControl::class);
        $ticketsBefore = $this->assertCleanScopeTickets();

        $initialPid = (int) DB::connection('control')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        DB::purge('control');
        $writerPid = (int) DB::connection('control')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame($initialPid, $writerPid);

        $current = $this->resolveSite('a')->physical;
        $closing = $control->close(self::ACCOUNT, $current->controlRevision);
        $drained = $control->drain(self::ACCOUNT, $closing);
        self::assertSame([$current->controlRevision + 1, $current->controlRevision + 2], [$closing, $drained]);

        $nextBinding = new PhysicalBinding('t09', 'primary', 1, 'first', bin2hex(random_bytes(32)));
        $appWriterPid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertSame(
            1,
            DB::table('dlv_installations')
                ->where('restore_epoch', $current->restoreEpoch)
                ->update(['restore_epoch' => $nextBinding->restoreEpoch]),
        );
        DB::purge('pgsql');
        $appReaderPid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame($appWriterPid, $appReaderPid);

        $verify = static function (PhysicalBinding $next): bool {
            app(PhysicalBindingVerifier::class)->verify($next, app(TenantContextResolver::class)->current(), DB::connection());
            return true;
        };

        try {
            $control->reopen(self::ACCOUNT, $drained, $current, $verify);
            self::fail('Expected ScopeContextMismatch when reopening with stale binding fence');
        } catch (ScopeContextMismatch $e) {
            self::assertSame('A verified new binding fence is required.', $e->getMessage());
        }

        $opened = $control->reopen(self::ACCOUNT, $drained, $nextBinding, $verify);
        DB::purge('control');
        $readerPid = (int) DB::connection('control')->selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame($writerPid, $readerPid);

        self::assertSame($ticketsBefore, $this->assertCleanScopeTickets());
        $reopened = $this->resolveSite('a')->physical;
        self::assertSame([$opened, 'open', $nextBinding->restoreEpoch], [$reopened->controlRevision, $reopened->mode, $reopened->restoreEpoch]);

        $this->siteA = $this->resolveSite('a');
        $this->siteB = $this->resolveSite('b');
        $this->editorA = app(SiteUserProvider::class)->member($this->siteA, self::EDITOR, 1);
        $this->editorB = app(SiteUserProvider::class)->member($this->siteB, self::OTHER, 1);
        $this->adminA = app(SiteUserProvider::class)->member($this->siteA, self::ADMIN, 1);
    }
}
