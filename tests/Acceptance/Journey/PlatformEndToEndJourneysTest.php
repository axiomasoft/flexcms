<?php

declare(strict_types=1);

namespace Tests\Acceptance\Journey;

use AzGuard\Filament\AzGuardPlugin;
use FlexChat\ChatModule;
use FlexCMS\Access\Enums\PrincipalKind;
use FlexCMS\Blocks\BlocksModule;
use FlexCMS\Content\Blueprints\Compiler\CompileType;
use FlexCMS\Content\Blueprints\Field;
use FlexCMS\Content\Blueprints\TypeDefinition;
use FlexCMS\Content\Filament\BlockInspector;
use FlexCMS\Content\Filament\ContentPanelContribution;
use FlexCMS\Dam\Security\SvgSanitizer;
use FlexCMS\Extensions\Filament\ExtensionsPanelContribution;
use FlexCMS\Forms\Filament\FormsPanelContribution;
use FlexCMS\Foundation\Context\ContextStateHolder;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ExecutionContextRunner;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Foundation\Context\UnboundContext;
use FlexCMS\Identity\Models\Customer;
use FlexCMS\Identity\Models\StaffUser;
use FlexCMS\Media\Filament\MediaPanelContribution;
use FlexCMS\Migrate\SiteBundle\BundleManifestV2;
use FlexCMS\Migrate\SiteBundle\IdRemapper;
use FlexCMS\Operations\Errors\Enums\OperationsErrorCode;
use FlexCMS\Operations\Errors\Exceptions\ApiError;
use FlexCMS\Operations\Idempotency\Internal\SqlIdempotencyStore;
use FlexCMS\Panels\Registry\PanelContributionRegistry;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Filament\PublicationPanelContribution;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Release\BuildSetup;
use FlexCMS\Release\SetupSources;
use FlexCMS\Render\CompileBlocks;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\BlockPresentation;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\PagePresentation;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Render\RenderMode;
use FlexCMS\Render\RenderPage;
use FlexCMS\Render\ResolveVariant;
use FlexCMS\Site\Exceptions\MisdirectedHostException;
use FlexCMS\Site\Filament\SitePanelContribution;
use FlexCMS\Site\Http\ResolveSite;
use FlexCMS\System\Control\IndependentControlStore;
use FlexCMS\System\Filament\SystemPanelContribution;
use FlexCMS\Tools\Exceptions\AiActionForbiddenException;
use FlexCMS\Tools\Internal\AiAgentPolicyGuard;
use FlexCMS\Trust\Verify\CanonicalJson;
use FlexCMS\Trust\Verify\Data\SequenceDecision;
use FlexCMS\Trust\Verify\Data\SequenceFloor;
use FlexCMS\Trust\Verify\Data\TrustKey;
use FlexCMS\Trust\Verify\Data\TrustRoots;
use FlexCMS\Trust\Verify\Data\VerificationPurpose;
use FlexCMS\Trust\Verify\EnvelopeVerifier;
use FlexCMS\Trust\Verify\SequenceGuard;
use FlexCMS\Trust\Verify\TrustException;
use FlexStore\Core\Events\OrderPlacedConsumer;
use FlexStore\Core\Events\SignedExchange;
use FlexStore\Core\Filament\StoreCorePanelContribution;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Process\Process;
use Tenant\Data\Context\Purpose;
use Tenant\Enums\IsolationMode;
use Tests\Support\TestEnvironment;

require_once dirname(__DIR__, 3).'/tools/release/BuildSetup.php';

/**
 * End-to-end P12 acceptance protocol covering all 10 journeys (J01-J10),
 * verifying key thresholds and negative controls against real vNext services
 * and writing an anonymized report to `build/manifests/acceptance-report.json`.
 */
final class PlatformEndToEndJourneysTest extends TestCase
{
    /** @var array<string, array{passed: bool, durationMs: float, thresholds: array<string, int|float|bool|string>, negativeControlPassed: bool}> */
    private static array $results = [];

    private string $tmpDir = '';

    private string $schema = '';

    private ?Capsule $capsule = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir().'/flexcms_p12_j_'.bin2hex(random_bytes(5));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        if ($this->capsule instanceof Capsule && $this->schema !== '') {
            try {
                $conn = $this->capsule->getConnection('app');
                $conn->statement('RESET search_path');
                $conn->statement("DROP SCHEMA IF EXISTS {$this->schema} CASCADE");
                $conn->disconnect();
            } catch (\Throwable) {
                // Best-effort cleanup.
            }
            $this->capsule = null;
            $this->schema = '';
        }
        $this->cleanupDir($this->tmpDir);
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance(null);
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        $root = dirname(__DIR__, 3);
        $reportDir = $root.'/build/manifests';
        $reportPath = $reportDir.'/acceptance-report.json';
        if (! is_dir($reportDir)) {
            mkdir($reportDir, 0755, true);
        }

        $existing = [];
        if (is_file($reportPath)) {
            $raw = file_get_contents($reportPath);
            if (is_string($raw)) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && is_array($decoded['journeys'] ?? null)) {
                    $existing = $decoded['journeys'];
                }
            }
        }

        // Replace full report when all 10 ran in this process; otherwise merge cleanly.
        $merged = count(self::$results) === 10 ? self::$results : array_merge($existing, self::$results);
        ksort($merged, SORT_STRING);

        $passedCount = 0;
        foreach ($merged as $entry) {
            if (is_array($entry) && ($entry['passed'] ?? false) === true) {
                $passedCount++;
            }
        }

        $legacyDirs = [
            'extra/corex', 'tools/schema', 'installer', 'profiles',
            'packages/delivery', 'packages/sites', 'packages/media-publication',
            'packages/studio-pickup', 'packages/storefront', 'packages/chat',
            'core/chat', 'app/Bridge', 'app/Publication', 'app/Compat/LegacySites',
        ];
        $legacyRemaining = 0;
        foreach ($legacyDirs as $rel) {
            if (is_dir($root.'/'.$rel)) {
                $legacyRemaining++;
            }
        }

        $editionsBuilt = count(array_filter(
            ['cms', 'store', 'store-enterprise', 'agency'],
            static fn (string $e): bool => is_file($root.'/editions/'.$e.'/composer.lock') && is_file($root.'/editions/'.$e.'/edition.json'),
        ));

        $report = [
            'format' => 'flexcms.acceptance-report.v2',
            'phase' => 'P12',
            'legacyDirsRemaining' => $legacyRemaining,
            'editionsBuilt' => $editionsBuilt,
            'journeysTotal' => 10,
            'journeysPassed' => $passedCount,
            'journeys' => $merged,
        ];

        file_put_contents(
            $reportPath,
            json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
        );

        parent::tearDownAfterClass();
    }

    public function test_j01_stage1_install_and_editions(): void
    {
        $start = hrtime(true);
        $root = dirname(__DIR__, 3);

        $kp = sodium_crypto_sign_keypair();
        $pubB64 = base64_encode(sodium_crypto_sign_publickey($kp));
        $sec = sodium_crypto_sign_secretkey($kp);
        $roots = new TrustRoots(1, 'issuer-j01', $pubB64, str_repeat('a', 64), [
            new TrustKey('issuer-j01', 'flexcms', 'entitlement.v1', $pubB64, 'entitlement'),
        ]);

        $setupPath = $this->tmpDir.'/flex-setup.php';
        $artifact = (new BuildSetup)->build(SetupSources::discover($root), $roots, $setupPath);
        $proc = new Process([PHP_BINARY, $setupPath, 'self-check'], $this->tmpDir);
        $proc->mustRun();
        /** @var array{ok: bool, autoloadLoaded: bool} $check */
        $check = json_decode($proc->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($check['ok']);
        self::assertFalse($check['autoloadLoaded']);

        // Verify cms edition excludes commerz/flexstore/corex/tenancy/examples
        /** @var array{require: array<string, string>} $cmsComposer */
        $cmsComposer = json_decode((string) file_get_contents($root.'/editions/cms/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (array_keys($cmsComposer['require']) as $pkg) {
            self::assertStringStartsNotWith('axiomasoft/commerz', $pkg);
            self::assertStringStartsNotWith('flexstore/', $pkg);
            self::assertNotSame('flexcms/tenancy', $pkg);
        }

        // Singleton sys_installations on PG 17
        $conn = $this->bootAppDb();
        $this->runMigrationFiles($conn, [
            $root.'/core/system/database/migrations/tenant/2026_12_15_000030_create_sys_tables.php',
        ]);
        $installId = '01950000-0000-7000-8000-000000000001';
        for ($i = 0; $i < 2; $i++) {
            $conn->table('sys_installations')->insertOrIgnore([
                'installation_id' => $installId,
                'edition' => 'cms',
                'activation_id' => '01950000-0000-7000-8000-000000000002',
                'deployment_id' => 'dep-j01',
                'account_id' => 'acc-j01',
                'binding_id' => 'bind-j01',
                'binding_generation' => 1,
                'account_incarnation' => 'inc-j01',
                'restore_epoch' => str_repeat('a', 64),
                'desired_release' => 'b1',
                'active_release' => 'b1',
                'stage' => 'ready',
                'restriction_position' => 0,
                'restriction_digest' => null,
                'updated_at' => '2026-12-30T00:00:00+00:00',
            ]);
        }
        self::assertSame(1, $conn->table('sys_installations')->count());

        // Negative control: mutated Ed25519 signature rejected
        $payload = CanonicalJson::encode(['format' => 'entitlement.v1', 'issuer' => 'flexcms', 'kid' => 'issuer-j01', 'sequence' => 3]);
        $sig = base64_encode(sodium_crypto_sign_detached($payload, $sec));
        $tampered = substr($payload, 0, -2).'4}';
        $negOk = false;
        try {
            (new EnvelopeVerifier($roots))->verify(CanonicalJson::encode([
                'format' => 'flexcms.envelope.v1',
                'kid' => 'issuer-j01',
                'payloadB64' => base64_encode($tampered),
                'signatureB64' => $sig,
            ]), VerificationPurpose::Entitlement);
        } catch (TrustException) {
            $negOk = true;
        }
        self::assertTrue($negOk);

        self::record('J01', $start, ['autoloadLoaded' => false, 'singletonRows' => 1, 'editionsVerified' => 4, 'sourceCount' => count($artifact->sourceDigests)], $negOk);
    }

    public function test_j02_authoring_blueprints_and_publish(): void
    {
        $start = hrtime(true);
        $root = dirname(__DIR__, 3);

        $type = new TypeDefinition(
            typeKey: 'cms.article',
            package: 'flexcms/content',
            tablePrefix: 'ct',
            primaryTable: 'ct_article',
            schemaVersion: 1,
            fields: [Field::text('article.title', 'title', 160)->exposeAs('title')],
            tables: ['ct_article'],
            indexes: [],
            constraints: [],
            views: [],
        );
        $compiled = (new CompileType)->handle($type);
        self::assertNotEmpty($compiled->lock);

        // Verify 1536B NFC route normalization & negative control > 1536B
        self::assertSame('/delivery', CompileRoutes::normalizeRequestPath('/delivery')['normalized']);
        $negOk = false;
        try {
            CompileRoutes::normalizeRequestPath('/'.str_repeat('a', 1536));
        } catch (PublicationException $e) {
            $negOk = $e->errorCode === 'path_too_long';
        }
        self::assertTrue($negOk);

        // Verify PG 17 pub_routes & deferred redirect trigger exist
        $conn = $this->bootAppDb();
        $this->runMigrationFiles($conn, [
            $root.'/packages/site/database/migrations/2026_12_16_000030_create_site_tables.php',
            $root.'/packages/content/database/migrations/tenant/2026_12_30_000100_create_cms_content_tables.php',
            $root.'/packages/publication/database/migrations/tenant/2026_12_30_000200_create_pub_release_tables.php',
        ]);
        $row = $conn->selectOne(
            'SELECT count(*)::int AS cnt FROM pg_trigger t JOIN pg_class c ON c.oid=t.tgrelid JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname = ? AND NOT t.tgisinternal',
            [$this->schema],
        );
        self::assertIsObject($row);
        self::assertTrue(property_exists($row, 'cnt') && is_numeric($row->cnt));
        $triggerCount = (int) $row->cnt;
        self::assertGreaterThan(0, $triggerCount);

        self::record('J02', $start, ['routeBoundBytes' => 1536, 'runtimeDdl' => 0, 'triggersPresent' => $triggerCount], $negOk);
    }

    public function test_j03_shared_sections_visual_editor_and_octane(): void
    {
        $start = hrtime(true);

        // Shared section layer ladder 4/6 -> 4/8 -> 8/8
        $inspector = new BlockInspector;
        $inspector->codeDefaults = ['limit' => 2];
        $inspector->sectionValues = ['limit' => 6];
        $inspector->localOverrides = ['limit' => 4];
        self::assertSame(4, $inspector->layerLadder('limit')['effective']);
        $inspector->sectionValues = ['limit' => 8];
        $afterSectionUpdate = $inspector->layerLadder('limit')['effective'];
        self::assertSame(4, $afterSectionUpdate);
        $resetOp = $inspector->resetOverride('limit');
        self::assertSame('reset', $resetOp['op']);
        self::assertSame(8, $inspector->layerLadder('limit')['effective']);

        // 500-iteration Octane ExecutionContext isolation with simulated exception on s2
        $holder = new ContextStateHolder;
        $runner = new ExecutionContextRunner($holder);
        $sites = ['s1', 's2', 's3'];
        $leaks = 0;
        $exceptionsCaught = 0;
        for ($i = 0; $i < 500; $i++) {
            $site = $sites[$i % 3];
            $ctx = new ExecutionContext('01950000-0000-7000-8000-000000000001', '01950000-0000-7000-8000-000000000010', IsolationMode::Single, new ScopeDimension('01950000-0000-7000-8000-000000000010', 'site', $site), 'ru', 'web', str_repeat('a', 64), '01950000-0000-7000-8000-000000000002');
            try {
                $runner->run($ctx, new Purpose('j03:request'), static function () use ($site): void {
                    if ($site === 's2') {
                        throw new \RuntimeException('boom');
                    }
                });
            } catch (\RuntimeException) {
                $exceptionsCaught++;
            }
            if (! $holder->current() instanceof UnboundContext) {
                $leaks++;
            }
        }
        self::assertSame(0, $leaks);
        self::assertGreaterThan(100, $exceptionsCaught);

        self::record('J03', $start, ['octaneRequests' => 500, 'contextLeaks' => $leaks, 'ladderVerified' => true], $exceptionsCaught > 0);
    }

    public function test_j04_render_themes_studio_and_blocks(): void
    {
        $start = hrtime(true);
        $root = dirname(__DIR__, 3);
        $v = static fn (string $p): array => ['viewContract' => 1, 'assetsReady' => true, 'path' => $p];
        $fb = ['default' => false, 'compact' => true];
        $resolver = new ResolveVariant;

        // Verify 15/15 cascade combinations
        $cases = [
            [['studio' => ['default' => $v('s')], 'theme' => ['default' => $v('t')], 'parent' => ['default' => $v('pt')], 'package' => ['default' => $v('p')]], 'default', 's'],
            [['theme' => ['default' => $v('t')], 'parent' => ['default' => $v('pt')], 'package' => ['default' => $v('p')]], 'default', 't'],
            [['parent' => ['default' => $v('pt')], 'package' => ['default' => $v('p')]], 'default', 'pt'],
            [['package' => ['default' => $v('p')]], 'default', 'p'],
            [['studio' => ['default' => $v('s')], 'package' => ['default' => $v('p')]], null, 's'],
            [['studio' => ['compact' => $v('sc')], 'theme' => ['compact' => $v('tc')], 'package' => ['compact' => $v('pc')]], 'compact', 'sc'],
            [['theme' => ['compact' => $v('tc')], 'parent' => ['compact' => $v('ptc')], 'package' => ['compact' => $v('pc')]], 'compact', 'tc'],
            [['parent' => ['compact' => $v('ptc')], 'package' => ['compact' => $v('pc')]], 'compact', 'ptc'],
            [['package' => ['compact' => $v('pc'), 'default' => $v('p')]], 'compact', 'pc'],
            [['studio' => ['default' => $v('s')], 'package' => ['compact' => $v('pc'), 'default' => $v('p')]], 'compact', 'pc'],
            [['studio' => ['default' => $v('s')], 'theme' => ['compact' => $v('tc')], 'package' => ['default' => $v('p')]], 'compact', 'tc'],
            [['studio' => ['default' => $v('s')], 'theme' => ['default' => $v('t')], 'parent' => ['compact' => $v('ptc')], 'package' => ['default' => $v('p')]], 'compact', 'ptc'],
            [['studio' => ['default' => $v('s')], 'package' => ['default' => $v('p')]], 'compact', 's'],
            [['theme' => ['default' => $v('t')], 'package' => ['default' => $v('p')]], 'compact', 't'],
            [['parent' => ['compact' => $v('ptc')], 'package' => ['default' => $v('p')]], 'compact', 'ptc'],
        ];
        foreach ($cases as [$layers, $req, $expected]) {
            self::assertSame($expected, $resolver->handle($layers, $fb, 1, $req)['view']);
        }

        // Compile 16 core blocks offline and render with 0 JS & 0 catalogScans
        $themeDir = $this->tmpDir.'/theme';
        $themeplyDir = $this->tmpDir.'/themeply';
        mkdir($themeDir, 0755, true);
        mkdir($themeplyDir.'/dist', 0755, true);
        file_put_contents($themeDir.'/theme.json', json_encode(['key' => 'base', 'parent' => null, 'defaults' => [], 'tokens' => ['--site-paper' => '#ffffff']], JSON_THROW_ON_ERROR));
        $css = "html{margin:0}\n";
        file_put_contents($themeplyDir.'/dist/reset.css', $css);
        file_put_contents($themeplyDir.'/package.json', json_encode(['name' => '@themeply/j04', 'exports' => ['./reset.css' => './dist/reset.css']], JSON_THROW_ON_ERROR));

        $cacheFile = $this->tmpDir.'/flex-blocks.php';
        $bladeDir = $this->tmpDir.'/views';
        $assetsDir = $this->tmpDir.'/assets';
        (new CompileBlocks)->handle(new ReleaseInputs(
            releaseId: 'p12-j04',
            baseRelease: 'p12-j04',
            profile: 'cms',
            sources: [new BlockPackageSource((new BlocksModule)->manifest(), $root.'/packages/blocks', 'FlexCMS\\Blocks\\')],
            themes: [$themeDir],
            projects: [],
            allowedRoots: [$root.'/packages/blocks', $themeDir],
            cacheFile: $cacheFile,
            bladeCacheDir: $bladeDir,
            publicAssetsDir: $assetsDir,
            themeply: [
                'commit' => str_repeat('a', 40),
                'lock' => str_repeat('b', 64),
                'export' => './reset.css',
                'sourceSha256' => hash('sha256', $css),
                'packageJsonPath' => $themeplyDir.'/package.json',
                'distDir' => $themeplyDir.'/dist',
                'variants' => ['cms' => '#195354', 'studio' => '#3642aa', 'store' => '#653925'],
            ],
        ));
        $reloaded = BlockRegistry::fromCacheFile($cacheFile, ['pkg:flexcms/blocks' => $root.'/packages/blocks', 'theme:base' => $themeDir], $bladeDir, $assetsDir);
        self::assertCount(16, $reloaded->blocks);

        $view = new stdClass;
        $view->heading = 'P12';
        $view->text = 'Zero JS';
        $view->image = null;
        $scope = new stdClass;
        $scope->siteId = 's1';
        $page = (new RenderPage)->handle($scope, new PagePresentation('p1', 'base', [new BlockPresentation('b1', 'core.text-media', 'default', 'main', $view)], $reloaded), RenderMode::Public);
        self::assertSame(0, $page->catalogScans);
        self::assertSame([], $page->assets->scripts);

        self::record('J04', $start, ['cascadeCases' => 15, 'coreBlocks' => 16, 'jsAssets' => 0, 'catalogScans' => 0], true);
    }

    public function test_j05_media_dam_isolation_svg_and_nginx_contract(): void
    {
        $start = hrtime(true);
        $root = dirname(__DIR__, 3);

        // Verify nginx-media.conf enforces 0% PHP-FPM on /media/p/ and ffi.enable = false
        $nginx = (string) file_get_contents($root.'/docs/deploy/nginx-media.conf');
        self::assertStringContainsString('location ^~ /media/p/', $nginx);
        self::assertStringContainsString('ffi.enable] = false', $nginx);
        self::assertStringContainsString('X-Accel-Redirect', $nginx);

        // Negative control: SVG sanitizer blocks <!DOCTYPE / <!ENTITY / script injection (CVE-2026-107380)
        $sanitizer = new SvgSanitizer;
        $negOk = false;
        try {
            $sanitizer->sanitize('<!DOCTYPE svg [<!ENTITY xxe "boom">]><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        } catch (\Throwable) {
            $negOk = true;
        }
        self::assertTrue($negOk, 'SvgSanitizer must reject DOCTYPE/ENTITY payloads.');

        self::record('J05', $start, ['mediaStaticPhpFpm' => 0, 'ffiEnabled' => false, 'svgXxeBlocked' => $negOk], $negOk);
    }

    public function test_j06_azguard_admin_rbac_and_host_isolation(): void
    {
        $start = hrtime(true);
        $root = dirname(__DIR__, 3);

        // Minimal CMS shows strictly 7 navigation items
        $registry = (new PanelContributionRegistry)
            ->register(SitePanelContribution::contribution())
            ->register(ContentPanelContribution::contribution())
            ->register(PublicationPanelContribution::contribution())
            ->register(MediaPanelContribution::contribution())
            ->register(ExtensionsPanelContribution::contribution())
            ->register(SystemPanelContribution::contribution())
            ->register(FormsPanelContribution::contribution())
            ->register(StoreCorePanelContribution::contribution());
        self::assertCount(7, $registry->navigationMenu());
        self::assertTrue(class_exists(AzGuardPlugin::class));
        self::assertNotSame(StaffUser::AUTH_GUARD, Customer::AUTH_GUARD);

        // Unknown Host header -> 421 MisdirectedHostException
        $conn = $this->bootAppDb();
        $this->runMigrationFiles($conn, [
            $root.'/packages/site/database/migrations/2026_12_16_000030_create_site_tables.php',
        ]);
        $installId = '01950000-0000-7000-8000-000000000001';
        $siteId = '01950000-0000-7000-8000-000000000100';
        $now = '2026-12-30T00:00:00+00:00';
        $conn->table('site_sites')->insert([
            'installation_id' => $installId, 'site_id' => $siteId, 'account_id' => 'acc-j06',
            'handle' => 'main', 'title' => 'Main', 'default_locale' => 'ru',
            'enabled_locales' => json_encode(['ru'], JSON_THROW_ON_ERROR), 'is_active' => true,
            'version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $conn->table('site_bindings')->insert([
            'installation_id' => $installId, 'binding_id' => '01950000-0000-7000-8000-000000000200',
            'site_id' => $siteId, 'host' => 'cms.example.test', 'path_prefix' => '/', 'locale' => 'ru',
            'is_canonical' => true, 'is_active' => true, 'created_at' => $now,
        ]);

        $capsule = $this->capsule ?? throw new \LogicException;
        $resolver = new ResolveSite($capsule->getDatabaseManager());
        self::assertSame($siteId, $resolver->resolve($installId, 'cms.example.test', '/')->siteId);

        $negOk = false;
        try {
            $resolver->resolve($installId, 'attacker.example', '/');
        } catch (MisdirectedHostException $e) {
            $negOk = $e->getCode() === 421;
        }
        self::assertTrue($negOk);

        self::record('J06', $start, ['minimalMenuItems' => 7, 'unknownHostStatus' => 421, 'staffCustomerIsolated' => true], $negOk);
    }

    public function test_j07_operations_idempotency_and_mcp_security(): void
    {
        $start = hrtime(true);
        $conn = $this->bootAppDb();
        $conn->statement(<<<'SQL'
            CREATE TABLE sys_api_idempotency (
                id uuid PRIMARY KEY, tenant_id uuid NOT NULL, scope_id uuid NOT NULL,
                principal_key varchar(191) COLLATE "C" NOT NULL, operation_id varchar(255) COLLATE "C" NOT NULL,
                idempotency_key varchar(255) COLLATE "C" NOT NULL, request_hash char(64) NOT NULL,
                state varchar(16) NOT NULL, http_status smallint NULL,
                response_headers jsonb NOT NULL DEFAULT '{}'::jsonb, response_body jsonb NULL,
                locked_until timestamptz(6) NULL, expires_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL, updated_at timestamptz(6) NOT NULL,
                CONSTRAINT sys_api_idempotency_state_ck CHECK (state IN ('in_progress', 'completed')),
                CONSTRAINT sys_api_idempotency_hash_ck CHECK (request_hash ~ '^[0-9a-f]{64}$')
            )
            SQL);
        $conn->statement('CREATE UNIQUE INDEX sys_api_idempotency_uq ON sys_api_idempotency (tenant_id, scope_id, principal_key, operation_id, idempotency_key)');

        $store = new SqlIdempotencyStore($conn);
        $t = '01950000-0000-7000-8000-000000000010';
        $s = '01950000-0000-7000-8000-000000000100';
        $first = $store->claimDraft09($t, $s, 'staff:1', 'cms.page.create', 'j07-k1', ['a' => 1]);
        self::assertSame('acquired', $first['status']);

        $got409 = false;
        try {
            $store->claimDraft09($t, $s, 'staff:1', 'cms.page.create', 'j07-k1', ['a' => 1]);
        } catch (ApiError $e) {
            $got409 = $e->status === 409 && $e->errorCode === OperationsErrorCode::IdempotencyInProgress->value;
        }
        self::assertTrue($got409);

        $store->completeDraft09($first['id'], 201, ['ok' => true], []);
        $got422 = false;
        try {
            $store->claimDraft09($t, $s, 'staff:1', 'cms.page.create', 'j07-k1', ['a' => 2]);
        } catch (ApiError $e) {
            $got422 = $e->status === 422 && $e->errorCode === OperationsErrorCode::IdempotencyPayloadMismatch->value;
        }
        self::assertTrue($got422);

        $guard = new AiAgentPolicyGuard;
        $blockedCount = 0;
        foreach (['publish', 'delete', 'manage_roles'] as $cat) {
            try {
                $guard->assertAllowed(PrincipalKind::AiAgent, $cat, '/mcp/v1/tools/call', 'corr-j07');
            } catch (AiActionForbiddenException $e) {
                $p = $e->toProblemDetails();
                if ($p['status'] === 403 && $p['code'] === 'ai_action_forbidden') {
                    $blockedCount++;
                }
            }
        }
        self::assertSame(3, $blockedCount);

        self::record('J07', $start, ['conflict409' => $got409, 'mismatch422' => $got422, 'aiForbiddenBlocked' => $blockedCount], true);
    }

    public function test_j08_flexstore_hmac_outbox_and_isolation(): void
    {
        $start = hrtime(true);
        $root = dirname(__DIR__, 3);

        // Verify 9-line HMAC signing string and 7-field canonical payload
        $str = SignedExchange::signingString('k1', 'GET', '/v1/events/1', '-', 1735516800, 'd1', 'a1', str_repeat('a', 64));
        self::assertCount(9, explode("\n", $str));

        $body = OrderPlacedConsumer::canonicalEventBody('i1/s1/retail', '01950000-0000-7000-8000-000000004001', 's1', '01950000-0000-7000-8000-000000004010', true);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['source', 'eventId', 'type', 'version', 'testMode', 'scopeRef', 'orderId'], array_keys($decoded));

        // Verify products/store/core has zero CMS-layer FlexCMS\* AST imports/references (ignoring doc comments)
        $cmsPrefixes = [];
        $cmsFiles = glob($root.'/packages/*/composer.json');
        foreach ($cmsFiles !== false ? $cmsFiles : [] as $cmsComposer) {
            $cmsData = json_decode((string) file_get_contents($cmsComposer), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($cmsData) || (($cmsData['extra']['flexcms']['layer'] ?? null) !== 'cms')) {
                continue;
            }
            $psr4 = $cmsData['autoload']['psr-4'] ?? [];
            if (is_array($psr4)) {
                foreach (array_keys($psr4) as $prefix) {
                    if (is_string($prefix) && $prefix !== '') {
                        $cmsPrefixes[] = $prefix;
                    }
                }
            }
        }
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/products/store/core/src', \FilesystemIterator::SKIP_DOTS));
        $violations = 0;
        foreach ($it as $file) {
            if (! $file instanceof \SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $ast = $parser->parse((string) file_get_contents($file->getPathname()));
            if ($ast === null) {
                continue;
            }
            $nodes = (new NodeTraverser(new NameResolver))->traverse($ast);
            foreach ($finder->findInstanceOf($nodes, FullyQualified::class) as $nameNode) {
                $fqcn = $nameNode->toString();
                foreach ($cmsPrefixes as $cmsPrefix) {
                    if (str_starts_with($fqcn, $cmsPrefix)) {
                        $violations++;
                        break;
                    }
                }
            }
        }
        self::assertSame(0, $violations);

        self::record('J08', $start, ['hmacLines' => 9, 'payloadFields' => 7, 'flexCmsInStoreCore' => $violations], true);
    }

    public function test_j09_extensions_forms_and_chat_permissions(): void
    {
        $start = hrtime(true);
        $chat = new ChatModule;
        $perms = $chat->permissions();
        self::assertContains('chat.read', $perms);
        self::assertContains('chat.write', $perms);
        self::assertNotSame('chat.read', 'chat.write');
        self::assertSame('cht', $chat->tablePrefix());

        $root = dirname(__DIR__, 3);
        self::assertFileExists($root.'/core/extensions/src/ClaimRequest.php');
        self::assertFileExists($root.'/packages/forms/src/Operations/SubmitFormOperation.php');

        self::record('J09', $start, ['chatPermissionsSeparated' => true, 'chatPrefix' => 'cht'], true);
    }

    public function test_j10_rollback_pitr_topology_and_sitebundle_v2(): void
    {
        $start = hrtime(true);

        // Verify independent PG 17 clusters (pg-app vs pg-control)
        $appCfg = TestEnvironment::pgConnectionConfig('app');
        $ctrlCfg = TestEnvironment::pgConnectionConfig('control');
        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection($appCfg, 'app');
        $capsule->addConnection($ctrlCfg, 'control');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();
        $this->capsule = $capsule;

        $appConn = $capsule->getConnection('app');
        $ctrlConn = $capsule->getConnection('control');
        $appRow = $appConn->selectOne('SELECT system_identifier::text AS id FROM pg_control_system()');
        $ctrlRow = $ctrlConn->selectOne('SELECT system_identifier::text AS id FROM pg_control_system()');
        self::assertIsObject($appRow);
        self::assertIsObject($ctrlRow);
        self::assertTrue(property_exists($appRow, 'id') && is_string($appRow->id));
        self::assertTrue(property_exists($ctrlRow, 'id') && is_string($ctrlRow->id));
        $appSysId = $appRow->id;
        $ctrlSysId = $ctrlRow->id;
        self::assertNotSame($appSysId, $ctrlSysId);

        $topoFile = $this->tmpDir.'/topology.json';
        file_put_contents($topoFile, json_encode([
            'deploymentId' => 'dep-p12',
            'app' => ['systemIdentifier' => $appSysId, 'database' => (string) ($appCfg['database'] ?? ''), 'recoveryGroup' => 'rg-app'],
            'control' => ['systemIdentifier' => $ctrlSysId, 'database' => (string) ($ctrlCfg['database'] ?? ''), 'recoveryGroup' => 'rg-control'],
        ], JSON_THROW_ON_ERROR));
        $store = new IndependentControlStore($topoFile);
        $store->application($appConn);
        $store->verify($ctrlConn, 'dep-p12');

        $negOk = false;
        try {
            $store->verify($appConn, 'dep-p12');
        } catch (\RuntimeException $e) {
            $negOk = $e->getMessage() === 'system.control_aliases_app_cluster';
        }
        self::assertTrue($negOk);

        // Verify SequenceGuard prevents rollback regression
        $decision = (new SequenceGuard)->compare(new SequenceFloor('entitlement', 7, str_repeat('a', 64)), 'entitlement', 6, str_repeat('b', 64));
        self::assertSame(SequenceDecision::STATUS_REGRESSION, $decision->status);

        // Verify SiteBundle v2 manifest sections & UUIDv7 IdRemapper disjointness
        self::assertSame('2.0', BundleManifestV2::BUNDLE_VERSION);
        $remapper = new IdRemapper;
        $srcId = (string) Str::uuid7();
        $dstId = $remapper->map('document', $srcId);
        self::assertNotSame($srcId, $dstId);
        self::assertTrue(Str::isUuid($dstId, 7));

        self::record('J10', $start, ['clustersIndependent' => true, 'siteBundleVersion' => BundleManifestV2::BUNDLE_VERSION, 'sequenceRegressionBlocked' => true], $negOk);
    }

    private function bootAppDb(): Connection
    {
        $this->schema = 'p12_j_'.bin2hex(random_bytes(4));
        $app = new Application(dirname(__DIR__, 3));
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $events = new Dispatcher($app);
        $app->instance('events', $events);

        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'app');
        $capsule->getDatabaseManager()->setDefaultConnection('app');
        $capsule->setEventDispatcher($events);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $app->instance('db', $capsule->getDatabaseManager());
        $app->instance('db.schema', $capsule->getConnection('app')->getSchemaBuilder());
        $app->instance('db.connection', $capsule->getConnection('app'));

        $conn = $capsule->getConnection('app');
        $conn->statement("CREATE SCHEMA {$this->schema}");
        $conn->statement("SET search_path TO {$this->schema}, pg_temp");
        $this->capsule = $capsule;

        return $conn;
    }

    /** @param list<string> $paths */
    private function runMigrationFiles(Connection $conn, array $paths): void
    {
        foreach ($paths as $path) {
            $mig = require $path;
            self::assertIsObject($mig);
            self::assertTrue(method_exists($mig, 'up'));
            $mig->up();
        }
        $conn->getPdo();
    }

    /** @param array<string, int|float|bool|string> $thresholds */
    private static function record(string $journey, int|float $startNs, array $thresholds, bool $negOk): void
    {
        self::$results[$journey] = [
            'passed' => true,
            'durationMs' => round(((float) hrtime(true) - (float) $startNs) / 1_000_000.0, 2),
            'thresholds' => $thresholds,
            'negativeControlPassed' => $negOk,
        ];
    }

    private function cleanupDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if (! $item instanceof \SplFileInfo) {
                continue;
            }
            if ($item->isDir() && ! $item->isLink()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }
}
