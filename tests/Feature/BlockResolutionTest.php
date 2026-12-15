<?php

declare(strict_types=1);

namespace FlexCMS\Tests\Feature;

use DomainException;
use FilesystemIterator;
use FlexCMS\Content\Blocks\TextMedia\Definition as TextMediaDefinition;
use FlexCMS\Render\Assets\CollectAssets;
use FlexCMS\Render\CompileBlocks;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\BlockPresentation;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\OverrideDescriptor;
use FlexCMS\Render\Data\PagePresentation;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\Render\Data\ThemeSelection;
use FlexCMS\Render\Data\ViewContract;
use FlexCMS\Render\Internal\TemplateGuard;
use FlexCMS\Render\RenderMode;
use FlexCMS\Render\RenderModule;
use FlexCMS\Render\RenderPage;
use FlexCMS\Render\RenderServiceProvider;
use FlexCMS\Render\ResolveVariant;
use FlexCMS\Render\SiteContext;
use FlexCMS\Render\Themes\BuildLayers;
use FlexCMS\Render\Themes\CheckOverride;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use stdClass;

final class BlockResolutionTest extends TestCase
{
    private string $repoRoot;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->repoRoot = dirname(__DIR__, 2);
        $this->tempDir = sys_get_temp_dir() . '/t08-test-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testCompileBlocksIsOrderIndependentAndMatchesRegistryB1Studio1(): void
    {
        $outA = $this->tempDir . '/build-a';
        $outB = $this->tempDir . '/build-b';

        $registryA = $this->compileDefaultRelease('b1-studio-1', 'b1', $outA);
        $registryB = $this->compileDefaultRelease('b1-studio-1', 'b1', $outB, reverseSources: true);

        self::assertSame($registryA->checksum, $registryB->checksum);
        self::assertSame(['core.text-media', 'studio.pickup-points'], array_keys($registryA->blocks));
        self::assertSame(['agency', 'showcase'], array_keys($registryA->themes));

        $expected = json_decode(
            (string) file_get_contents($this->repoRoot . '/plan/examples/blocks/fixtures/expected/registry-b1-studio-1.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $layers = (new BuildLayers())->handle(
            new SiteContext('s1'),
            new ThemeSelection('agency'),
            $registryA,
        );
        $resolver = new ResolveVariant();
        $pickupSpec = $registryA->require('studio.pickup-points');
        $pickupLayers = $layers->forBlock('studio.pickup-points');

        foreach ($expected['selected'] as $variant => $expectedView) {
            $resolved = $resolver->handle($pickupLayers, $pickupSpec->allowFallback, $pickupSpec->viewContract, $variant);
            self::assertSame($expectedView['layer'], $resolved['layer']);
            self::assertSame($expectedView['path'], $resolved['view']);
            $entry = $pickupLayers[$resolved['layer']][$resolved['variant']];
            self::assertSame($expectedView['sourceHash'], $entry['sourceHash']);
            $actualStyleHashes = array_map(
                static fn (string $k): string => $registryA->assets->entries[$k]['sha256'],
                $entry['assetKeys'],
            );
            self::assertSame($expectedView['styles'], $actualStyleHashes);
        }

        // Public asset manifest must never leak private server paths or PHP class names.
        $manifestJson = (string) file_get_contents($registryA->assets->manifestFilePath());
        self::assertStringNotContainsString($this->repoRoot, $manifestJson);
        self::assertStringNotContainsString('FlexCMS\\', $manifestJson);
        self::assertStringNotContainsString('Studio\\', $manifestJson);

        // Cache file reloads without scanning directories and matches checksum.
        $reloaded = BlockRegistry::fromCacheFile(
            $outA . '/bootstrap/cache/flex-blocks.php',
            $registryA->rootMap,
            $registryA->bladeCacheDir,
            $registryA->assets->publicAssetsDir,
        );
        self::assertSame($registryA->checksum, $reloaded->checksum);

        // Verify RenderModule & RenderServiceProvider bind cleanly in a real Laravel Application without Storefront.
        $module = new RenderModule();
        self::assertSame('flexcms/render', $module->manifest()->composerName);
        $app = new Application($this->tempDir);
        Container::setInstance($app);
        $provider = new RenderServiceProvider($app);
        $provider->register();
        $provider->boot();
        self::assertTrue($app->bound(CompileBlocks::class));
        self::assertTrue($app->bound(RenderPage::class));
        self::assertFalse($app->bound('Commerz\\Sales\\Checkout\\Contracts\\Checkout'));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function c5VariantsCases(): iterable
    {
        $file = dirname(__DIR__, 2) . '/plan/examples/blocks/fixtures/cases/variants.json';
        $rows = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        foreach ($rows as $index => $row) {
            yield sprintf('%02d-%s', $index + 1, $row['name']) => [$row];
        }
    }

    /**
     * Covers all 15 C5 cases: 1-10 pure resolution matrix and 11-15 real graph, multi-site, assets, and releases.
     *
     * @param array<string, mixed> $case
     */
    #[DataProvider('c5VariantsCases')]
    public function testAllFifteenC5VariantAndAssetCases(array $case): void
    {
        $name = $case['name'];

        if (isset($case['parents'])) {
            $this->assertC5Case11ThemeCycle($case);
            return;
        }
        if (isset($case['afterSite'])) {
            $this->assertC5Case12SecondSiteIsolation();
            return;
        }
        if (isset($case['copies'])) {
            $this->assertC5Case13AssetInheritAndDeduplication();
            return;
        }
        if (isset($case['replace'])) {
            $this->assertC5Case14AssetReplacement();
            return;
        }
        if (isset($case['oldAssetsRequired'])) {
            $this->assertC5Case15TwoReleasesOldTab();
            return;
        }

        // Cases 1-10: exact C5 layer resolution matrix.
        $declared = ['default' => false, 'compact' => false, 'legacy' => true];
        $resolve = new ResolveVariant();
        $layers = [];
        foreach ($case['available'] as $candidate) {
            [$layer, $variant] = explode(':', $candidate, 2);
            $layers[$layer][$variant] = [
                'path' => $candidate,
                'viewContract' => ($case['badContract'] ?? '') === $candidate ? 2 : 1,
                'assetsReady' => ($case['missingAsset'] ?? '') !== $candidate,
            ];
        }

        if (!str_contains($case['expect'], ':')) {
            $this->expectException(DomainException::class);
            $this->expectExceptionMessage($case['expect']);
            $resolve->handle($layers, $declared, 1, $case['requested']);
            return;
        }

        $result = $resolve->handle($layers, $declared, 1, $case['requested']);
        self::assertSame($case['expect'], $result['view'], "Case {$name}");
        self::assertSame($case['expect'], $result['layer'] . ':' . $result['variant']);
        self::assertSame($case['fallback'] ?? false, $result['fallback']);
    }

    public function testHtmlWithoutJsAndPreviewIsolationAndWarmup(): void
    {
        $out = $this->tempDir . '/render-out';
        $registry = $this->compileDefaultRelease('b1-studio-1', 'b1', $out);
        $renderer = new RenderPage();

        $presentation = new PagePresentation(
            pageId: 'delivery',
            theme: 'agency',
            blocks: [
                new BlockPresentation(
                    instanceId: 'intro-2',
                    blockKey: 'core.text-media',
                    variant: 'default',
                    slot: 'main',
                    viewData: $this->textMediaView('Как получить заказ', 'Вход со двора.'),
                ),
                new BlockPresentation(
                    instanceId: 'front-7',
                    blockKey: 'studio.pickup-points',
                    variant: 'compact',
                    slot: 'main',
                    viewData: $this->pickupView('Пункты выдачи', [
                        ['title' => 'Пункт на площади', 'address' => 'Тестовая площадь, 1'],
                    ]),
                ),
            ],
            registry: $registry,
        );

        $public = $renderer->handle(new SiteContext('s1'), $presentation, RenderMode::Public);
        self::assertSame(0, $public->catalogScans);
        self::assertSame([], $public->assets->scripts);
        self::assertSame([], $public->trace);
        self::assertStringNotContainsString('<script', $public->html);
        self::assertStringNotContainsString('wire:id', $public->html);
        self::assertStringContainsString('<h2>Как получить заказ</h2>', $public->html);
        self::assertMatchesRegularExpression('/<span>Тестовая площадь, 1<\/span>\s*<strong>Пункт на площади<\/strong>/', $public->html);

        // Repeat render uses warmed precompiled cache with zero scans.
        $publicRepeat = $renderer->handle(new SiteContext('s1'), $presentation, RenderMode::Public);
        self::assertSame($public->html, $publicRepeat->html);
        self::assertSame(0, $publicRepeat->catalogScans);

        // Preview renders identical HTML and exposes studio trace ONLY in preview mode.
        $preview = $renderer->handle(new SiteContext('s1'), $presentation, RenderMode::Preview);
        self::assertSame($public->html, $preview->html);
        self::assertCount(2, $preview->trace);
        self::assertSame('package', $preview->trace[0]['layer']);
        self::assertSame('project', $preview->trace[1]['layer']);
        self::assertSame('projects/s1/blocks/studio.pickup-points/compact.blade.php', $preview->trace[1]['view']);

        // Themeply CSS tokens are scoped under [data-site] and wrap long unbroken addresses.
        $themeCssPath = $out . '/public' . $public->assets->styles[0]['publicPath'];
        $themeCss = (string) file_get_contents($themeCssPath);
        self::assertStringContainsString('[data-site]{--site-accent:#125644;--site-ink:#172737;--site-paper:#ffffff}', $themeCss);
        $listCss = (string) file_get_contents($out . '/public' . $public->assets->styles[1]['publicPath']);
        self::assertStringContainsString('overflow-wrap: anywhere', $listCss);
    }

    public function testCheckOverrideCompatibilityAndB2UpgradeBlocking(): void
    {
        $baseSource = (string) file_get_contents(
            $this->repoRoot . '/packages/studio-pickup/blocks/PickupPoints/views/compact.blade.php',
        );
        $baseHash = hash('sha256', $baseSource);
        $overrideSource = (string) file_get_contents(
            $this->repoRoot . '/projects/s1/blocks/studio.pickup-points/compact.blade.php',
        );
        $override = new OverrideDescriptor(
            block: 'studio.pickup-points',
            variant: 'compact',
            owner: 'studio',
            baseRelease: 'b1',
            basePath: 'blocks/PickupPoints/views/compact.blade.php',
            baseHash: $baseHash,
            viewContract: 1,
            assets: 'inherit',
            overridePath: 'blocks/studio.pickup-points/compact.blade.php',
            templateSource: $overrideSource,
            sourceHash: hash('sha256', $overrideSource),
        );

        $checker = new CheckOverride();

        // 1. Base changed class name in b2 keeping viewContract=1 -> review_required with sourceDiff.
        $b2CompatibleSource = str_replace('pickup__row', 'pickup__row pickup__row--v2', $baseSource);
        $entry = $checker->handle($override, new ViewContract(
            block: 'studio.pickup-points',
            variant: 'compact',
            version: 1,
            requiredSlots: ['title', 'address'],
            requiredInputs: ['id', 'title', 'address'],
            currentBaseHash: hash('sha256', $b2CompatibleSource),
            currentBaseSource: $b2CompatibleSource,
            previousBaseHash: $baseHash,
            previousBaseSource: $baseSource,
        ));
        self::assertTrue($entry->compatible);
        self::assertTrue($entry->baseChanged);
        self::assertTrue($entry->requiresReview);
        self::assertSame('review_required', $entry->status);
        self::assertNotEmpty($entry->sourceDiff['added']);

        // 2. Missing base snapshot explicitly reports incomplete_base, never zero diff.
        $incomplete = $checker->handle($override, new ViewContract(
            block: 'studio.pickup-points',
            variant: 'compact',
            version: 1,
            currentBaseHash: null,
        ));
        self::assertFalse($incomplete->baseAvailable);
        self::assertSame('incomplete_base', $incomplete->status);

        // 3. P2 MissingSlot: b2 renames/requires a new slot -> view_contract_mismatch blocks b2 release!
        $ws = $this->copyWorkspaceToTemp();
        $b2PkgCompact = $ws . '/packages/studio-pickup/blocks/PickupPoints/views/compact.blade.php';
        $b2Updated = str_replace('$point->address', '$point->streetAddress', $baseSource);
        file_put_contents($b2PkgCompact, $b2Updated);

        try {
            $this->compileFromRoot($ws, 'b2', 'b1', $this->tempDir . '/b2-blocked', baseSnapshots: [
                'b1' => [
                    'studio.pickup-points' => [
                        'compact' => ['baseHash' => $baseHash, 'source' => $baseSource],
                    ],
                ],
                'b2' => [
                    'studio.pickup-points' => [
                        'compact' => ['requiredSlots' => ['streetAddress']],
                    ],
                ],
            ]);
            self::fail('Expected view_contract_mismatch when required slot is missing in override.');
        } catch (DomainException $e) {
            self::assertStringContainsString('view_contract_mismatch', $e->getMessage());
            self::assertStringContainsString('missing_required_slot:streetAddress', $e->getMessage());
        }
    }

    public function testRollbackRestoresPreviousReleaseRegistryAndAssets(): void
    {
        $ws = $this->copyWorkspaceToTemp();
        $b2Ws = $this->copyWorkspaceToTemp();
        $out = $this->tempDir . '/rollback';
        $publicAssets = $out . '/public/assets';

        $b1 = $this->compileFromRoot($ws, 'b1', 'b1', $out, publicAssetsDir: $publicAssets);

        // Upgrade base compact template in separate b2 release tree while keeping viewContract=1.
        $pkgCompact = $b2Ws . '/packages/studio-pickup/blocks/PickupPoints/views/compact.blade.php';
        $b1Source = (string) file_get_contents($pkgCompact);
        $b2Source = str_replace('pickup__row', 'pickup__row pickup__row--b2', $b1Source);
        file_put_contents($pkgCompact, $b2Source);

        $b2 = $this->compileFromRoot(
            $b2Ws,
            'b2',
            'b1',
            $out,
            previousRegistry: $b1,
            baseSnapshots: [
                'b1' => [
                    'studio.pickup-points' => [
                        'compact' => ['baseHash' => hash('sha256', $b1Source), 'source' => $b1Source],
                    ],
                ],
            ],
            oldAssetsRequired: true,
            publicAssetsDir: $publicAssets,
        );

        // Simulate rollback to b1 by reloading b1 cache file and rendering without recompiling or Node.
        $restoredB1 = BlockRegistry::fromCacheFile(
            $out . '/b1/bootstrap/cache/flex-blocks.php',
            $b1->rootMap,
            $b1->bladeCacheDir,
            $b1->assets->publicAssetsDir,
        );
        $renderer = new RenderPage();
        $renderedB1 = $renderer->handle(
            new SiteContext('s2'),
            new PagePresentation('delivery', 'agency', [
                new BlockPresentation('front-7', 'studio.pickup-points', 'compact', 'main', $this->pickupView('Пункты', [
                    ['title' => 'A', 'address' => 'B'],
                ])),
            ], $restoredB1),
            RenderMode::Public,
        );
        $renderedB2 = $renderer->handle(
            new SiteContext('s2'),
            new PagePresentation('delivery', 'agency', [
                new BlockPresentation('front-7', 'studio.pickup-points', 'compact', 'main', $this->pickupView('Пункты', [
                    ['title' => 'A', 'address' => 'B'],
                ])),
            ], $b2),
            RenderMode::Public,
        );

        self::assertSame('b1', $renderedB1->releaseId);
        self::assertStringNotContainsString('pickup__row--b2', $renderedB1->html);
        self::assertStringContainsString('pickup__row--b2', $renderedB2->html);
        self::assertStringStartsWith('/assets/b1/', $renderedB1->assets->styles[0]['publicPath']);
        self::assertStringStartsWith('/assets/b2/', $renderedB2->assets->styles[0]['publicPath']);
    }

    public function testT09EditorSchemaHandoffContract(): void
    {
        $registry = $this->compileDefaultRelease('b1-studio-1', 'b1', $this->tempDir . '/handoff');
        $schema = $registry->editorSchema();

        self::assertSame('b1-studio-1', $schema['releaseId']);
        self::assertArrayHasKey('core.text-media', $schema['blocks']);
        self::assertArrayHasKey('studio.pickup-points', $schema['blocks']);

        $pickup = $schema['blocks']['studio.pickup-points'];
        self::assertSame(['main'], $pickup['allowedSlots']);
        self::assertSame(['default', 'compact'], $pickup['allowedVariants']);
        self::assertSame(['schema', 'theme', 'call', 'shared', 'local', 'locked'], $pickup['fields']['limit']['allowedLayers']);
        self::assertSame('Пункты выдачи', $pickup['lang']['ru']['label']);

        $encoded = json_encode($schema, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($this->repoRoot, $encoded);
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function negativeBoundaryInjections(): iterable
    {
        // 1. Extra / forbidden element
        yield 'extra project blade file' => ['extra_project_file', 'unexpected_override_file'];
        yield 'extra package view file' => ['extra_package_file', 'unexpected_package_file'];
        yield 'extra key in override.json' => ['extra_override_key', 'invalid_override_manifest'];
        yield 'extra key in theme.json' => ['extra_theme_key', 'invalid_theme_manifest'];
        yield 'forbidden php directive in template' => ['forbidden_blade_php', 'forbidden_template_construct'];
        yield 'second dom owner marker' => ['second_dom_owner', 'second_dom_owner'];
        yield 'storefront reader in cms profile' => ['storefront_in_cms', 'forbidden_store_dependency'];

        // 2. Invalid path / symlink / traversal
        yield 'symlink in project override' => ['symlink_override', 'symlink_forbidden'];
        yield 'path traversal in override css' => ['path_traversal_css', 'path_traversal'];
        yield 'case collision in package views' => ['case_collision', 'case_collision'];
        yield 'root outside allowedRoots' => ['outside_allowed_roots', 'outside_allowed_roots'];

        // 3. Registration conflict / duplicate
        yield 'duplicate block key' => ['duplicate_block_key', 'duplicate_block_key'];
        yield 'duplicate module' => ['duplicate_module', 'duplicate_module'];
        yield 'duplicate theme key' => ['duplicate_theme', 'duplicate_theme'];
        yield 'theme depth exceeded' => ['theme_depth_exceeded', 'theme_depth_exceeded'];
        yield 'asset version conflict' => ['asset_version_conflict', 'asset_version_conflict'];
        yield 'unknown active theme in BuildLayers' => ['unknown_theme', 'unknown_theme'];
        yield 'forbidden slot in RenderPage' => ['forbidden_slot', 'forbidden_slot'];

        // 4. Spoofed / tampered source
        yield 'spoofed override baseHash' => ['spoofed_base_hash', 'base_hash_mismatch'];
        yield 'spoofed override owner' => ['spoofed_owner', 'invalid_override_manifest'];
        yield 'tampered themeply source sha256' => ['tampered_themeply', 'themeply_source_mismatch'];
        yield 'tampered flex-blocks cache checksum' => ['tampered_cache_checksum', 'registry_checksum_mismatch'];
        yield 'tampered source after cache build' => ['tampered_source_after_cache', 'registry_source_drift'];
        yield 'tampered compiled blade header' => ['tampered_compiled_blade', 'compiled_view_mismatch'];
    }

    #[DataProvider('negativeBoundaryInjections')]
    public function testNegativeBoundaryInjectionsFailAtRealBoundary(string $case, string $expectedError): void
    {
        $ws = $this->copyWorkspaceToTemp();
        $out = $this->tempDir . '/neg-' . $case;

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($expectedError);

        switch ($case) {
            case 'extra_project_file':
                file_put_contents($ws . '/projects/s1/blocks/studio.pickup-points/evil.blade.php', '<p>evil</p>');
                $this->compileFromRoot($ws, 'b1-neg', 'b1', $out);
                return;

            case 'extra_package_file':
                file_put_contents($ws . '/packages/studio-pickup/blocks/PickupPoints/views/extra.blade.php', '<p>extra</p>');
                $this->compileFromRoot($ws, 'b1-neg', 'b1', $out);
                return;

            case 'extra_override_key':
                $path = $ws . '/projects/s1/blocks/studio.pickup-points/override.json';
                $json = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
                $json['unexpected'] = true;
                file_put_contents($path, json_encode($json, JSON_THROW_ON_ERROR));
                $this->compileFromRoot($ws, 'b1-neg', 'b1', $out);
                return;

            case 'extra_theme_key':
                $path = $ws . '/themes/agency/theme.json';
                $json = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
                $json['evil'] = 1;
                file_put_contents($path, json_encode($json, JSON_THROW_ON_ERROR));
                $this->compileFromRoot($ws, 'b1-neg', 'b1', $out);
                return;

            case 'forbidden_blade_php':
                file_put_contents(
                    $ws . '/projects/s1/blocks/studio.pickup-points/compact.blade.php',
                    '@php echo app("config"); @endphp',
                );
                $this->compileFromRoot($ws, 'b1-neg', 'b1', $out);
                return;

            case 'second_dom_owner':
                $registry = $this->compileFromRoot($ws, 'b1-neg', 'b1', $out);
                TemplateGuard::assertSingleDomOwnerInHtml(
                    '<div data-widget-root="pickup-1"></div><div data-widget-root="pickup-1"></div>',
                );
                return;

            case 'storefront_in_cms':
                $defFile = $ws . '/packages/studio-pickup/blocks/PickupPoints/Definition.php';
                $php = (string) file_get_contents($defFile);
                $php = str_replace(
                    'namespace Studio\\Pickup\\Blocks\\PickupPoints;',
                    'namespace FlexCMS\\NegStoreReader\\Blocks\\PickupPoints;',
                    $php,
                );
                $php = str_replace(
                    'ListPickupPoints::class',
                    "'FlexStore\\\\Storefront\\\\Queries\\\\ListOffers'",
                    $php,
                );
                file_put_contents($defFile, $php);
                require_once $defFile;
                $sources = [
                    new BlockPackageSource(
                        ModuleManifest::make('flexcms/content')->components([TextMediaDefinition::class]),
                        $ws . '/packages/content',
                        'FlexCMS\\Content\\Blocks\\',
                    ),
                    new BlockPackageSource(
                        ModuleManifest::make('studio/pickup')->components(['FlexCMS\\NegStoreReader\\Blocks\\PickupPoints\\Definition']),
                        $ws . '/packages/studio-pickup',
                        'FlexCMS\\NegStoreReader\\Blocks\\',
                    ),
                ];
                $this->compileWithSources($ws, $sources, 'b1-neg', 'b1', $out);
                return;

            case 'symlink_override':
                unlink($ws . '/projects/s1/blocks/studio.pickup-points/compact.blade.php');
                symlink(
                    $ws . '/packages/studio-pickup/blocks/PickupPoints/views/compact.blade.php',
                    $ws . '/projects/s1/blocks/studio.pickup-points/compact.blade.php',
                );
                $this->compileFromRoot($ws, 'b1-neg', 'b1', $out);
                return;

            case 'path_traversal_css':
                $path = $ws . '/projects/s1/blocks/studio.pickup-points/override.json';
                $json = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
                $json['assets'] = ['replace' => ['compact' => '../../evil.css']];
                $json['assetVersion'] = 1;
                file_put_contents($path, json_encode($json, JSON_THROW_ON_ERROR));
                $this->compileFromRoot($ws, 'b1-neg', 'b1', $out);
                return;

            case 'case_collision':
                file_put_contents($ws . '/packages/studio-pickup/blocks/PickupPoints/views/Compact.blade.php', '<p>dup</p>');
                $this->compileFromRoot($ws, 'b1-neg', 'b1', $out);
                return;

            case 'outside_allowed_roots':
                $inputs = $this->buildInputs($ws, $this->defaultSources($ws), 'b1-neg', 'b1', $out);
                $restricted = new ReleaseInputs(
                    releaseId: $inputs->releaseId,
                    baseRelease: $inputs->baseRelease,
                    profile: $inputs->profile,
                    sources: $inputs->sources,
                    themes: $inputs->themes,
                    projects: $inputs->projects,
                    allowedRoots: [$ws . '/packages/content'],
                    cacheFile: $inputs->cacheFile,
                    bladeCacheDir: $inputs->bladeCacheDir,
                    publicAssetsDir: $inputs->publicAssetsDir,
                    themeply: $inputs->themeply,
                );
                (new CompileBlocks())->handle($restricted);
                return;

            case 'duplicate_block_key':
                $dupFile = $ws . '/packages/content/blocks/TextMedia/DuplicateDefinition.php';
                $php = (string) file_get_contents($ws . '/packages/content/blocks/TextMedia/Definition.php');
                $php = str_replace('final class Definition', 'final class DuplicateDefinition', $php);
                file_put_contents($dupFile, $php);
                require_once $dupFile;
                $sources = [
                    new BlockPackageSource(
                        ModuleManifest::make('flexcms/content')->components([TextMediaDefinition::class]),
                        $ws . '/packages/content',
                        'FlexCMS\\Content\\Blocks\\',
                    ),
                    new BlockPackageSource(
                        ModuleManifest::make('studio/dup')->components(['FlexCMS\\Content\\Blocks\\TextMedia\\DuplicateDefinition']),
                        $ws . '/packages/content',
                        'FlexCMS\\Content\\Blocks\\',
                    ),
                ];
                $this->compileWithSources($ws, $sources, 'b1-neg', 'b1', $out);
                return;

            case 'duplicate_module':
                $sources = $this->defaultSources($ws);
                $sources[] = $sources[0];
                $this->compileWithSources($ws, $sources, 'b1-neg', 'b1', $out);
                return;

            case 'duplicate_theme':
                $inputs = $this->buildInputs($ws, $this->defaultSources($ws), 'b1-neg', 'b1', $out);
                $dupThemes = new ReleaseInputs(
                    releaseId: $inputs->releaseId,
                    baseRelease: $inputs->baseRelease,
                    profile: $inputs->profile,
                    sources: $inputs->sources,
                    themes: [$ws . '/themes/agency', $ws . '/themes/agency'],
                    projects: $inputs->projects,
                    allowedRoots: $inputs->allowedRoots,
                    cacheFile: $inputs->cacheFile,
                    bladeCacheDir: $inputs->bladeCacheDir,
                    publicAssetsDir: $inputs->publicAssetsDir,
                    themeply: $inputs->themeply,
                );
                (new CompileBlocks())->handle($dupThemes);
                return;

            case 'theme_depth_exceeded':
                mkdir($ws . '/themes/grandchild', 0755, true);
                file_put_contents($ws . '/themes/grandchild/theme.json', json_encode([
                    'key' => 'grandchild',
                    'parent' => 'showcase',
                    'defaults' => [],
                    'tokens' => ['--site-ink' => '#111111'],
                ], JSON_THROW_ON_ERROR));
                $inputs = $this->buildInputs($ws, $this->defaultSources($ws), 'b1-neg', 'b1', $out);
                $deep = new ReleaseInputs(
                    releaseId: $inputs->releaseId,
                    baseRelease: $inputs->baseRelease,
                    profile: $inputs->profile,
                    sources: $inputs->sources,
                    themes: [$ws . '/themes/agency', $ws . '/themes/showcase', $ws . '/themes/grandchild'],
                    projects: $inputs->projects,
                    allowedRoots: $inputs->allowedRoots,
                    cacheFile: $inputs->cacheFile,
                    bladeCacheDir: $inputs->bladeCacheDir,
                    publicAssetsDir: $inputs->publicAssetsDir,
                    themeply: $inputs->themeply,
                );
                (new CompileBlocks())->handle($deep);
                return;

            case 'asset_version_conflict':
                $registry = $this->compileFromRoot($ws, 'b1-neg', 'b1', $out);
                $conflictingEntry = $registry->assets->entries['studio.pickup-points:list@1'];
                $conflictingEntry['sha256'] = str_repeat('0', 64);
                $assets = $registry->assets;
                $modifiedTheme = new \FlexCMS\Render\Data\ReleaseAssets(
                    $assets->releaseId,
                    $assets->baseRelease,
                    $assets->profile,
                    $assets->themeply,
                    ['agency' => $conflictingEntry],
                    $assets->entries,
                    $assets->manifestRelativePath,
                    $assets->publicAssetsDir,
                    $assets->manifest,
                );
                (new CollectAssets())->handle($modifiedTheme, new \FlexCMS\Render\Data\SelectedViews('s1', 'agency', [
                    ['instanceId' => 'a', 'blockKey' => 'studio.pickup-points', 'layer' => 'package', 'variant' => 'default', 'assetKeys' => ['studio.pickup-points:list@1']],
                ]));
                return;

            case 'unknown_theme':
                $registry = $this->compileFromRoot($ws, 'b1-neg', 'b1', $out);
                (new BuildLayers())->handle(new SiteContext('s1'), new ThemeSelection('missing-theme'), $registry);
                return;

            case 'forbidden_slot':
                $registry = $this->compileFromRoot($ws, 'b1-neg', 'b1', $out);
                (new RenderPage())->handle(
                    new SiteContext('s1'),
                    new PagePresentation('delivery', 'agency', [
                        new BlockPresentation('x', 'core.text-media', 'default', 'sidebar', $this->textMediaView('a', 'b')),
                    ], $registry),
                    RenderMode::Public,
                );
                return;

            case 'spoofed_base_hash':
                $path = $ws . '/projects/s1/blocks/studio.pickup-points/override.json';
                $json = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
                $json['baseHash'] = str_repeat('a', 64);
                file_put_contents($path, json_encode($json, JSON_THROW_ON_ERROR));
                $this->compileFromRoot($ws, 'b1-neg', 'b1', $out);
                return;

            case 'spoofed_owner':
                $path = $ws . '/projects/s1/blocks/studio.pickup-points/override.json';
                $json = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
                $json['owner'] = 'attacker';
                file_put_contents($path, json_encode($json, JSON_THROW_ON_ERROR));
                $this->compileFromRoot($ws, 'b1-neg', 'b1', $out);
                return;

            case 'tampered_themeply':
                $inputs = $this->buildInputs($ws, $this->defaultSources($ws), 'b1-neg', 'b1', $out);
                $badThemeply = $inputs->themeply;
                $badThemeply['sourceSha256'] = str_repeat('f', 64);
                $tampered = new ReleaseInputs(
                    releaseId: $inputs->releaseId,
                    baseRelease: $inputs->baseRelease,
                    profile: $inputs->profile,
                    sources: $inputs->sources,
                    themes: $inputs->themes,
                    projects: $inputs->projects,
                    allowedRoots: $inputs->allowedRoots,
                    cacheFile: $inputs->cacheFile,
                    bladeCacheDir: $inputs->bladeCacheDir,
                    publicAssetsDir: $inputs->publicAssetsDir,
                    themeply: $badThemeply,
                );
                (new CompileBlocks())->handle($tampered);
                return;

            case 'tampered_cache_checksum':
                $registry = $this->compileFromRoot($ws, 'b1-neg', 'b1', $out);
                $cacheFile = $out . '/b1-neg/bootstrap/cache/flex-blocks.php';
                $data = require $cacheFile;
                $data['profile'] = 'store';
                file_put_contents($cacheFile, "<?php\nreturn " . var_export($data, true) . ";\n");
                BlockRegistry::fromCacheFile($cacheFile, $registry->rootMap, $registry->bladeCacheDir, $registry->assets->publicAssetsDir);
                return;

            case 'tampered_source_after_cache':
                $registry = $this->compileFromRoot($ws, 'b1-neg', 'b1', $out);
                file_put_contents($ws . '/packages/content/blocks/TextMedia/views/default.blade.php', '<p>tampered</p>');
                BlockRegistry::fromCacheFile($out . '/b1-neg/bootstrap/cache/flex-blocks.php', $registry->rootMap, $registry->bladeCacheDir, $registry->assets->publicAssetsDir);
                return;

            case 'tampered_compiled_blade':
                $registry = $this->compileFromRoot($ws, 'b1-neg', 'b1', $out);
                $compiledPath = $registry->compiledViewFile(RenderMode::Public, array_key_first($registry->compiledViews['public']));
                file_put_contents($compiledPath, '<?php echo "tampered";');
                (new RenderPage())->handle(
                    new SiteContext('s1'),
                    new PagePresentation('delivery', 'agency', [
                        new BlockPresentation('intro-2', 'core.text-media', 'default', 'main', $this->textMediaView('a', 'b')),
                    ], $registry),
                    RenderMode::Public,
                );
                return;
        }
    }

    /**
     * @param array<string, mixed> $case
     */
    private function assertC5Case11ThemeCycle(array $case): void
    {
        $ws = $this->copyWorkspaceToTemp();
        $agencyPath = $ws . '/themes/agency/theme.json';
        $agency = json_decode((string) file_get_contents($agencyPath), true, flags: JSON_THROW_ON_ERROR);
        $agency['parent'] = $case['parents']['agency'];
        file_put_contents($agencyPath, json_encode($agency, JSON_THROW_ON_ERROR));

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($case['expect']);
        $this->compileFromRoot($ws, 'b1-cycle', 'b1', $this->tempDir . '/cycle');
    }

    private function assertC5Case12SecondSiteIsolation(): void
    {
        $out = $this->tempDir . '/second-site';
        $registry = $this->compileDefaultRelease('b1-studio-1', 'b1', $out);
        $renderer = new RenderPage();

        $s1Page = new PagePresentation('delivery', 'agency', [
            new BlockPresentation('front-7', 'studio.pickup-points', 'compact', 'main', $this->pickupView('S1', [
                ['title' => 'T1', 'address' => 'A1'],
            ])),
        ], $registry);
        $s2Page = new PagePresentation('delivery', 'agency', [
            new BlockPresentation('front-7', 'studio.pickup-points', 'compact', 'main', $this->pickupView('S2', [
                ['title' => 'T2', 'address' => 'A2'],
            ])),
        ], $registry);

        $firstS1 = $renderer->handle(new SiteContext('s1'), $s1Page, RenderMode::Preview);
        $secondS2 = $renderer->handle(new SiteContext('s2'), $s2Page, RenderMode::Preview);

        self::assertSame('project', $firstS1->trace[0]['layer']);
        self::assertSame('package', $secondS2->trace[0]['layer']);
        self::assertMatchesRegularExpression('/<strong>T2<\/strong>\s*<span>A2<\/span>/', $secondS2->html);

        try {
            $renderer->handle(new SiteContext('s2'), new PagePresentation('delivery', 'agency', [
                new BlockPresentation('bad', 'studio.pickup-points', 'ghost', 'main', $this->pickupView('S2', [])),
            ], $registry), RenderMode::Public);
            self::fail('Expected unknown_variant exception on s2');
        } catch (DomainException $e) {
            self::assertSame('unknown_variant', $e->getMessage());
        }

        $afterExceptionS1 = $renderer->handle(new SiteContext('s1'), $s1Page, RenderMode::Preview);
        self::assertSame('project', $afterExceptionS1->trace[0]['layer']);
        self::assertStringNotContainsString('T2', $afterExceptionS1->html);
    }

    private function assertC5Case13AssetInheritAndDeduplication(): void
    {
        $out = $this->tempDir . '/inherit-dedup';
        $registry = $this->compileDefaultRelease('b1-studio-1', 'b1', $out);
        $renderer = new RenderPage();

        $page = new PagePresentation('delivery', 'agency', [
            new BlockPresentation('b-1', 'studio.pickup-points', 'compact', 'main', $this->pickupView('P1', [['title' => 'A', 'address' => '1']])),
            new BlockPresentation('b-2', 'studio.pickup-points', 'default', 'main', $this->pickupView('P2', [['title' => 'B', 'address' => '2']])),
            new BlockPresentation('b-3', 'studio.pickup-points', 'compact', 'main', $this->pickupView('P3', [['title' => 'C', 'address' => '3']])),
        ], $registry);

        $rendered = $renderer->handle(new SiteContext('s1'), $page, RenderMode::Preview);
        self::assertSame('project', $rendered->trace[0]['layer']);
        self::assertSame('theme', $rendered->trace[1]['layer']);
        self::assertSame('project', $rendered->trace[2]['layer']);

        self::assertSame(
            ['theme:agency', 'studio.pickup-points:list', 'studio.pickup-points:compact'],
            $rendered->assets->styleIds(),
        );
        self::assertSame([], $rendered->assets->scripts);
    }

    private function assertC5Case14AssetReplacement(): void
    {
        $ws = $this->copyWorkspaceToTemp();
        $out = $this->tempDir . '/asset-replace';
        $overrideDir = $ws . '/projects/s1/blocks/studio.pickup-points';
        file_put_contents($overrideDir . '/project-compact.css', ".pickup--compact { border-color: #125644; }\n");
        $overrideJson = json_decode((string) file_get_contents($overrideDir . '/override.json'), true, flags: JSON_THROW_ON_ERROR);
        $overrideJson['assets'] = ['replace' => ['compact' => 'project-compact.css']];
        $overrideJson['assetVersion'] = 1;
        file_put_contents($overrideDir . '/override.json', json_encode($overrideJson, JSON_THROW_ON_ERROR));

        $registry = $this->compileFromRoot($ws, 'b1-replace', 'b1', $out);
        $rendered = (new RenderPage())->handle(
            new SiteContext('s1'),
            new PagePresentation('delivery', 'agency', [
                new BlockPresentation('b-1', 'studio.pickup-points', 'compact', 'main', $this->pickupView('P1', [['title' => 'A', 'address' => '1']])),
                new BlockPresentation('b-2', 'studio.pickup-points', 'default', 'main', $this->pickupView('P2', [['title' => 'B', 'address' => '2']])),
            ], $registry),
            RenderMode::Public,
        );

        self::assertSame(
            ['theme:agency', 'studio.pickup-points:list', 'studio.pickup-points:s1-compact'],
            $rendered->assets->styleIds(),
        );

        // Version mismatch must stop compilation.
        $overrideJson['assetVersion'] = 2;
        file_put_contents($overrideDir . '/override.json', json_encode($overrideJson, JSON_THROW_ON_ERROR));
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('asset_version_mismatch');
        $this->compileFromRoot($ws, 'b1-replace-bad', 'b1', $this->tempDir . '/asset-replace-bad');
    }

    private function assertC5Case15TwoReleasesOldTab(): void
    {
        $ws = $this->copyWorkspaceToTemp();
        $out = $this->tempDir . '/two-releases';
        $publicAssets = $out . '/public/assets';

        $b1 = $this->compileFromRoot($ws, 'b1', 'b1', $out, publicAssetsDir: $publicAssets);
        $b1AssetPath = $out . '/public' . $b1->assets->entries['studio.pickup-points:compact@1']['publicPath'];
        $b1Bytes = (string) file_get_contents($b1AssetPath);

        $pkgCompactCss = $ws . '/packages/studio-pickup/blocks/PickupPoints/assets/compact.css';
        file_put_contents($pkgCompactCss, $b1Bytes . "/* b2 */\n");

        $b2 = $this->compileFromRoot($ws, 'b2', 'b1', $out, previousRegistry: $b1, oldAssetsRequired: true, publicAssetsDir: $publicAssets);
        $b2AssetPath = $out . '/public' . $b2->assets->entries['studio.pickup-points:compact@1']['publicPath'];
        $b2Bytes = (string) file_get_contents($b2AssetPath);

        self::assertNotSame($b1AssetPath, $b2AssetPath);
        self::assertSame($b1Bytes, (string) file_get_contents($b1AssetPath));
        self::assertNotSame($b1Bytes, $b2Bytes);

        // Missing previous release asset blocks switching when oldAssetsRequired=true.
        unlink($b1AssetPath);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('previous_release_assets_missing');
        $this->compileFromRoot($ws, 'b3', 'b1', $out, previousRegistry: $b1, oldAssetsRequired: true, publicAssetsDir: $publicAssets);
    }

    private function compileDefaultRelease(
        string $releaseId,
        string $baseRelease,
        string $outDir,
        bool $reverseSources = false,
    ): BlockRegistry {
        $sources = $this->defaultSources($this->repoRoot);
        if ($reverseSources) {
            $sources = array_reverse($sources);
        }

        return $this->compileWithSources($this->repoRoot, $sources, $releaseId, $baseRelease, $outDir);
    }

    /**
     * @param array<string, mixed> $baseSnapshots
     */
    private function compileFromRoot(
        string $root,
        string $releaseId,
        string $baseRelease,
        string $outBase,
        ?BlockRegistry $previousRegistry = null,
        array $baseSnapshots = [],
        bool $oldAssetsRequired = false,
        ?string $publicAssetsDir = null,
    ): BlockRegistry {
        return $this->compileWithSources(
            $root,
            $this->defaultSources($root),
            $releaseId,
            $baseRelease,
            $outBase . '/' . $releaseId,
            $previousRegistry,
            $baseSnapshots,
            $oldAssetsRequired,
            $publicAssetsDir,
        );
    }

    /**
     * @param list<BlockPackageSource> $sources
     * @param array<string, mixed> $baseSnapshots
     */
    private function compileWithSources(
        string $root,
        array $sources,
        string $releaseId,
        string $baseRelease,
        string $outDir,
        ?BlockRegistry $previousRegistry = null,
        array $baseSnapshots = [],
        bool $oldAssetsRequired = false,
        ?string $publicAssetsDir = null,
    ): BlockRegistry {
        $inputs = $this->buildInputs(
            $root,
            $sources,
            $releaseId,
            $baseRelease,
            $outDir,
            $previousRegistry,
            $baseSnapshots,
            $oldAssetsRequired,
            $publicAssetsDir,
        );

        return (new CompileBlocks())->handle($inputs);
    }

    /**
     * @param list<BlockPackageSource> $sources
     * @param array<string, mixed> $baseSnapshots
     */
    private function buildInputs(
        string $root,
        array $sources,
        string $releaseId,
        string $baseRelease,
        string $outDir,
        ?BlockRegistry $previousRegistry = null,
        array $baseSnapshots = [],
        bool $oldAssetsRequired = false,
        ?string $publicAssetsDir = null,
    ): ReleaseInputs {
        $themeJson = json_decode((string) file_get_contents($this->repoRoot . '/profiles/theme.json'), true, flags: JSON_THROW_ON_ERROR);
        $workspaceJson = json_decode((string) file_get_contents($this->repoRoot . '/profiles/workspace.json'), true, flags: JSON_THROW_ON_ERROR);
        $themeplyCssDir = getenv('THEMEPLY_CSS_DIR') ?: ($this->repoRoot . '/tests/Fixtures/themeply/packages/css');
        $publicRoot = $publicAssetsDir ?? ($outDir . '/public/assets');
        if ($previousRegistry !== null && $publicAssetsDir === null) {
            $publicRoot = $previousRegistry->assets->publicAssetsDir;
        }

        return new ReleaseInputs(
            releaseId: $releaseId,
            baseRelease: $baseRelease,
            profile: 'cms',
            sources: $sources,
            themes: [$root . '/themes/agency', $root . '/themes/showcase'],
            projects: ['s1' => $root . '/projects/s1'],
            allowedRoots: [
                $root . '/packages/content',
                $root . '/packages/studio-pickup',
                $root . '/themes',
                $root . '/projects',
            ],
            cacheFile: $outDir . '/bootstrap/cache/flex-blocks.php',
            bladeCacheDir: $outDir . '/storage/framework/views',
            publicAssetsDir: $publicAssetsDir ?? ($outDir . '/public/assets'),
            themeply: [
                'commit' => $workspaceJson['themeon']['commit'],
                'lock' => $themeJson['lock'],
                'export' => './reset.css',
                'sourceSha256' => $themeJson['sha256'],
                'packageJsonPath' => $themeplyCssDir . '/package.json',
                'distDir' => $themeplyCssDir . '/dist',
                'variants' => $themeJson['variants'],
            ],
            previousRegistry: $previousRegistry,
            baseSnapshots: $baseSnapshots,
            oldAssetsRequired: $oldAssetsRequired,
        );
    }

    /**
     * @return list<BlockPackageSource>
     */
    private function defaultSources(string $root): array
    {
        return [
            new BlockPackageSource(
                ModuleManifest::make('flexcms/content')->title('CMS Content')->components([TextMediaDefinition::class]),
                $root . '/packages/content',
                'FlexCMS\\Content\\Blocks\\',
            ),
            new BlockPackageSource(
                ModuleManifest::make('studio/pickup')->title('Studio Pickup')->components([\Studio\Pickup\Blocks\PickupPoints\Definition::class]),
                $root . '/packages/studio-pickup',
                'Studio\\Pickup\\Blocks\\',
            ),
        ];
    }

    private function textMediaView(string $heading, string $text): object
    {
        $view = new stdClass();
        $view->heading = $heading;
        $view->text = $text;
        $view->image = null;

        return $view;
    }

    /**
     * @param list<array{title: string, address: string, district?: string}> $points
     */
    private function pickupView(string $label, array $points): object
    {
        $view = new stdClass();
        $view->label = $label;
        $view->emptyText = 'Пока нет доступных пунктов.';
        $view->items = array_map(static function (array $row): object {
            $item = new stdClass();
            $item->title = $row['title'];
            $item->address = $row['address'];
            if (isset($row['district'])) {
                $item->district = $row['district'];
            }
            return $item;
        }, $points);

        return $view;
    }

    private function copyWorkspaceToTemp(): string
    {
        $target = $this->tempDir . '/ws-' . bin2hex(random_bytes(4));
        foreach (['packages/content', 'packages/studio-pickup', 'themes', 'projects'] as $rel) {
            $this->copyDir($this->repoRoot . '/' . $rel, $target . '/' . $rel);
        }

        return $target;
    }

    private function copyDir(string $src, string $dst): void
    {
        mkdir($dst, 0755, true);
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $item) {
            $sub = substr($item->getPathname(), strlen($src) + 1);
            $dest = $dst . DIRECTORY_SEPARATOR . $sub;
            if ($item->isDir()) {
                mkdir($dest, 0755, true);
            } else {
                copy($item->getPathname(), $dest);
            }
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if ($item->isLink() || !$item->isDir()) {
                unlink($item->getPathname());
            } else {
                rmdir($item->getPathname());
            }
        }
        rmdir($dir);
    }
}
