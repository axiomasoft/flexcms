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
use FlexCMS\Render\Internal\PathGuard;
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
            self::assertSame(
                hash_file('sha256', $this->repoRoot . '/' . $expectedView['path']),
                $entry['sourceHash'],
            );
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
     * Covers all 15 C5 cases: pure ResolveVariant matrix AND real CompileBlocks + BuildLayers + RenderPage pipeline.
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

        // 1. Pure ResolveVariant matrix check.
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
            $thrown = false;
            try {
                $resolve->handle($layers, $declared, 1, $case['requested']);
            } catch (DomainException $e) {
                $thrown = true;
                self::assertStringContainsString($case['expect'], $e->getMessage(), "Case {$name}");
            }
            self::assertTrue($thrown, "Expected exception {$case['expect']} for case {$name}");
        } else {
            $result = $resolve->handle($layers, $declared, 1, $case['requested']);
            self::assertSame($case['expect'], $result['view'], "Case {$name}");
            self::assertSame($case['expect'], $result['layer'] . ':' . $result['variant']);
            self::assertSame($case['fallback'] ?? false, $result['fallback']);
        }

        // 2. Real CompileBlocks + BuildLayers + RenderPage end-to-end execution for cases 1-10.
        $this->assertRealCompiledC5Case($case);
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
        self::assertNull($public->selectedViews);
        self::assertStringNotContainsString('<script', $public->html);
        self::assertStringNotContainsString('wire:id', $public->html);
        self::assertStringContainsString('<h2>Как получить заказ</h2>', $public->html);
        self::assertMatchesRegularExpression('/<span>Тестовая площадь, 1<\/span>\s*<strong>Пункт на площади<\/strong>/', $public->html);

        // Repeat render uses warmed precompiled cache with zero scans.
        $publicRepeat = $renderer->handle(new SiteContext('s1'), $presentation, RenderMode::Public);
        self::assertSame($public->html, $publicRepeat->html);
        self::assertSame(0, $publicRepeat->catalogScans);
        self::assertNull($publicRepeat->selectedViews);

        // Preview renders identical HTML and exposes studio trace + selectedViews ONLY in preview mode.
        $preview = $renderer->handle(new SiteContext('s1'), $presentation, RenderMode::Preview);
        self::assertSame($public->html, $preview->html);
        self::assertCount(2, $preview->trace);
        self::assertNotNull($preview->selectedViews);
        self::assertCount(2, $preview->selectedViews->entries);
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
            contractVariables: ['point'],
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
        $defFile = $ws . '/packages/studio-pickup/blocks/PickupPoints/Definition.php';
        $b2DefClass = 'FlexCMS\\MissingSlotB2_' . bin2hex(random_bytes(3)) . '\\Blocks\\PickupPoints\\Definition';
        $b2DefNs = substr($b2DefClass, 0, (int) strrpos($b2DefClass, '\\'));
        $b2DefPhp = str_replace(
            [
                'namespace Studio\\Pickup\\Blocks\\PickupPoints;',
                "'requiredSlots' => ['title', 'address'],",
            ],
            [
                "namespace {$b2DefNs};",
                "'requiredSlots' => ['title', 'streetAddress'],",
            ],
            (string) file_get_contents($defFile),
        );
        file_put_contents($defFile, $b2DefPhp);
        require_once $defFile;
        $b2Sources = [
            new BlockPackageSource(
                ModuleManifest::make('flexcms/content')->components([TextMediaDefinition::class]),
                $ws . '/packages/content',
                'FlexCMS\\Content\\Blocks\\',
            ),
            new BlockPackageSource(
                ModuleManifest::make('studio/pickup')->components([$b2DefClass]),
                $ws . '/packages/studio-pickup',
                substr($b2DefNs, 0, -strlen('PickupPoints')),
            ),
        ];

        try {
            $this->compileWithSources($ws, $b2Sources, 'b2', 'b1', $this->tempDir . '/b2-blocked', baseSnapshots: [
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
        // 1. T08v2-R1-02: Base b1 (CLI) excludes projects/s1 so s1 renders package (title -> address);
        //    b1-studio-1 (CLI --profile=studio) includes projects/s1 (address -> title);
        //    rolling back to b1 restores package (title -> address) and original CSS digest on s1.
        $cliOut = $this->tempDir . '/rollback-cli';
        $b1Cli = new \Symfony\Component\Process\Process([
            PHP_BINARY,
            $this->repoRoot . '/tools/release/compile-blocks.php',
            '--fixtures',
            '--profile=cms',
            '--release=b1',
            '--out=' . $cliOut . '/b1',
        ]);
        $b1Cli->mustRun();
        $studioCli = new \Symfony\Component\Process\Process([
            PHP_BINARY,
            $this->repoRoot . '/tools/release/compile-blocks.php',
            '--fixtures',
            '--profile=studio',
            '--release=b1-studio-1',
            '--out=' . $cliOut . '/b1-studio-1',
        ]);
        $studioCli->mustRun();

        $baseRootMap = [
            'pkg:flexcms/content' => $this->repoRoot . '/packages/content',
            'pkg:studio/pickup' => $this->repoRoot . '/packages/studio-pickup',
            'theme:agency' => $this->repoRoot . '/themes/agency',
            'theme:showcase' => $this->repoRoot . '/themes/showcase',
        ];
        $studioRootMap = $baseRootMap + ['project:s1' => $this->repoRoot . '/projects/s1'];

        $regB1Base = BlockRegistry::fromCacheFile(
            $cliOut . '/b1/bootstrap/cache/flex-blocks.php',
            $baseRootMap,
            $cliOut . '/b1/storage/framework/views',
            $cliOut . '/b1/public/assets',
        );
        $regStudio = BlockRegistry::fromCacheFile(
            $cliOut . '/b1-studio-1/bootstrap/cache/flex-blocks.php',
            $studioRootMap,
            $cliOut . '/b1-studio-1/storage/framework/views',
            $cliOut . '/b1-studio-1/public/assets',
        );
        self::assertSame([], $regB1Base->projects);
        self::assertArrayHasKey('s1', $regStudio->projects);

        $renderer = new RenderPage();
        $s1Facts = $this->pickupView('Пункты', [['title' => 'A', 'address' => 'B']]);
        $s1InB1 = $renderer->handle(
            new SiteContext('s1'),
            new PagePresentation('delivery', 'agency', [
                new BlockPresentation('front-7', 'studio.pickup-points', 'compact', 'main', $s1Facts),
            ], $regB1Base),
            RenderMode::Preview,
        );
        $s1InStudio = $renderer->handle(
            new SiteContext('s1'),
            new PagePresentation('delivery', 'agency', [
                new BlockPresentation('front-7', 'studio.pickup-points', 'compact', 'main', $s1Facts),
            ], $regStudio),
            RenderMode::Preview,
        );
        self::assertSame('package', $s1InB1->trace[0]['layer']);
        self::assertSame('packages/studio-pickup/blocks/PickupPoints/views/compact.blade.php', $s1InB1->trace[0]['view']);
        self::assertMatchesRegularExpression('/<strong>A<\/strong>\s*<span>B<\/span>/', $s1InB1->html);

        self::assertSame('project', $s1InStudio->trace[0]['layer']);
        self::assertSame('projects/s1/blocks/studio.pickup-points/compact.blade.php', $s1InStudio->trace[0]['view']);
        self::assertMatchesRegularExpression('/<span>B<\/span>\s*<strong>A<\/strong>/', $s1InStudio->html);

        // Reload b1 registry after switching back from b1-studio-1 -> s1 returns to package (title -> address) and original CSS hashes.
        $restoredB1FromCli = BlockRegistry::fromCacheFile(
            $cliOut . '/b1/bootstrap/cache/flex-blocks.php',
            $baseRootMap,
            $cliOut . '/b1/storage/framework/views',
            $cliOut . '/b1/public/assets',
        );
        $s1AfterRollback = $renderer->handle(
            new SiteContext('s1'),
            new PagePresentation('delivery', 'agency', [
                new BlockPresentation('front-7', 'studio.pickup-points', 'compact', 'main', $s1Facts),
            ], $restoredB1FromCli),
            RenderMode::Preview,
        );
        self::assertSame('package', $s1AfterRollback->trace[0]['layer']);
        self::assertSame($s1InB1->html, $s1AfterRollback->html);
        self::assertSame($s1InB1->assets->styleHashes(), $s1AfterRollback->assets->styleHashes());
        self::assertSame(0, $s1AfterRollback->catalogScans);

        // 2. Also verify release asset rollback across b1 -> b2 (updated package compact CSS/Blade) -> b1 on s1.
        $ws = $this->copyWorkspaceToTemp();
        $b2Ws = $this->copyWorkspaceToTemp();
        $out = $this->tempDir . '/rollback';
        $publicAssets = $out . '/public/assets';

        $b1 = $this->compileFromRoot($ws, 'b1', 'b1', $out, publicAssetsDir: $publicAssets, includeProjects: false);

        // Upgrade base compact template AND compact CSS in separate b2 release tree while keeping viewContract=1.
        $pkgCompact = $b2Ws . '/packages/studio-pickup/blocks/PickupPoints/views/compact.blade.php';
        $b1Source = (string) file_get_contents($pkgCompact);
        $b2Source = str_replace('pickup__row', 'pickup__row pickup__row--b2', $b1Source);
        file_put_contents($pkgCompact, $b2Source);

        $pkgCompactCss = $b2Ws . '/packages/studio-pickup/blocks/PickupPoints/assets/compact.css';
        $b1Css = (string) file_get_contents($pkgCompactCss);
        file_put_contents($pkgCompactCss, $b1Css . "\n.pickup__row--b2 { gap: 0.75rem; }\n");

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

        // Simulate rollback to b1 by reloading b1 cache file and rendering s1 without recompiling or Node.
        $restoredB1 = BlockRegistry::fromCacheFile(
            $out . '/b1/bootstrap/cache/flex-blocks.php',
            $b1->rootMap,
            $b1->bladeCacheDir,
            $b1->assets->publicAssetsDir,
        );
        $renderedB1 = $renderer->handle(
            new SiteContext('s1'),
            new PagePresentation('delivery', 'agency', [
                new BlockPresentation('front-7', 'studio.pickup-points', 'compact', 'main', $this->pickupView('Пункты', [
                    ['title' => 'A', 'address' => 'B'],
                ])),
            ], $restoredB1),
            RenderMode::Public,
        );
        $renderedB2 = $renderer->handle(
            new SiteContext('s1'),
            new PagePresentation('delivery', 'agency', [
                new BlockPresentation('front-7', 'studio.pickup-points', 'compact', 'main', $this->pickupView('Пункты', [
                    ['title' => 'A', 'address' => 'B'],
                ])),
            ], $b2),
            RenderMode::Public,
        );
        $renderedB2S2 = $renderer->handle(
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
        self::assertMatchesRegularExpression('/<strong>A<\/strong>\s*<span>B<\/span>/', $renderedB1->html);
        self::assertMatchesRegularExpression('/<span>B<\/span>\s*<strong>A<\/strong>/', $renderedB2->html);
        self::assertStringContainsString('pickup__row--b2', $renderedB2S2->html);
        self::assertStringStartsWith('/assets/b1/', $renderedB1->assets->styles[0]['publicPath']);
        self::assertStringStartsWith('/assets/b2/', $renderedB2->assets->styles[0]['publicPath']);
        self::assertNotSame(
            $restoredB1->assets->entries['studio.pickup-points:compact@1']['sha256'] ?? null,
            $b2->assets->entries['studio.pickup-points:compact@1']['sha256'] ?? null,
        );
        self::assertNotSame($renderedB1->assets->styleHashes(), $renderedB2->assets->styleHashes());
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
        yield 'missing default variant view' => ['missing_default_variant_view', 'missing_variant_view'];
        yield 'missing non-package variant at render' => ['missing_non_package_variant', 'variant_missing'];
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
                $baseSrc = (string) file_get_contents($ws . '/packages/studio-pickup/blocks/PickupPoints/views/compact.blade.php');
                $defaultSrc = (string) file_get_contents($ws . '/packages/studio-pickup/blocks/PickupPoints/views/default.blade.php');
                $path = $ws . '/projects/s1/blocks/studio.pickup-points/override.json';
                $json = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
                $json['baseHash'] = str_repeat('a', 64);
                file_put_contents($path, json_encode($json, JSON_THROW_ON_ERROR));
                $this->compileFromRoot($ws, 'b1-neg', 'b1', $out, baseSnapshots: [
                    'b1' => [
                        'studio.pickup-points' => [
                            'default' => ['baseHash' => hash('sha256', $defaultSrc), 'source' => $defaultSrc],
                            'compact' => ['baseHash' => hash('sha256', $baseSrc), 'source' => $baseSrc],
                        ],
                    ],
                ]);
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

            case 'missing_default_variant_view':
                $defFile = $ws . '/packages/content/blocks/TextMedia/Definition.php';
                $cls = 'FlexCMS\\NegMissingDef_' . bin2hex(random_bytes(3)) . '\\Blocks\\TextMedia\\Definition';
                $ns = substr($cls, 0, (int) strrpos($cls, '\\'));
                $php = str_replace(
                    [
                        'namespace FlexCMS\\Content\\Blocks\\TextMedia;',
                        "'default' => ['view' => 'views/default.blade.php', 'css' => []],",
                    ],
                    [
                        "namespace {$ns};",
                        "'default' => ['view' => null, 'css' => []],",
                    ],
                    (string) file_get_contents($defFile),
                );
                file_put_contents($defFile, $php);
                require_once $defFile;
                $sources = [
                    new BlockPackageSource(ModuleManifest::make('flexcms/content')->components([$cls]), $ws . '/packages/content', substr($ns, 0, -strlen('TextMedia'))),
                    new BlockPackageSource(ModuleManifest::make('studio/pickup')->components([\Studio\Pickup\Blocks\PickupPoints\Definition::class]), $ws . '/packages/studio-pickup', 'Studio\\Pickup\\Blocks\\'),
                ];
                $this->compileWithSources($ws, $sources, 'b1-neg', 'b1', $out);
                return;

            case 'missing_non_package_variant':
                $this->removeDirectory($ws . '/projects/s1/blocks');
                unlink($ws . '/packages/studio-pickup/blocks/PickupPoints/views/compact.blade.php');
                $defFile = $ws . '/packages/studio-pickup/blocks/PickupPoints/Definition.php';
                $cls = 'FlexCMS\\NegMissingVar_' . bin2hex(random_bytes(3)) . '\\Blocks\\PickupPoints\\Definition';
                $ns = substr($cls, 0, (int) strrpos($cls, '\\'));
                $php = str_replace(
                    [
                        'namespace Studio\\Pickup\\Blocks\\PickupPoints;',
                        "'compact' => ['view' => 'views/compact.blade.php', 'css' => ['assets/compact.css']],",
                    ],
                    [
                        "namespace {$ns};",
                        "'compact' => ['view' => null, 'css' => ['assets/compact.css']],",
                    ],
                    (string) file_get_contents($defFile),
                );
                file_put_contents($defFile, $php);
                require_once $defFile;
                $sources = [
                    new BlockPackageSource(ModuleManifest::make('flexcms/content')->components([TextMediaDefinition::class]), $ws . '/packages/content', 'FlexCMS\\Content\\Blocks\\'),
                    new BlockPackageSource(ModuleManifest::make('studio/pickup')->components([$cls]), $ws . '/packages/studio-pickup', substr($ns, 0, -strlen('PickupPoints'))),
                ];
                $registry = $this->compileWithSources($ws, $sources, 'b1-neg', 'b1', $out);
                (new RenderPage())->handle(
                    new SiteContext('s1'),
                    new PagePresentation('delivery', 'agency', [
                        new BlockPresentation('front-7', 'studio.pickup-points', 'compact', 'main', $this->pickupView('P', [['title' => 'T', 'address' => 'A']])),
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

    public function testR1Defect01IncompleteReleaseAndNullPreviousBlocked(): void
    {
        $ws = $this->copyWorkspaceToTemp();
        $out = $this->tempDir . '/r1-01';

        try {
            $this->compileFromRoot($ws, 'b1-no-prev', 'b1', $out, previousRegistry: null, oldAssetsRequired: true);
            self::fail('Expected previous_release_assets_missing when oldAssetsRequired=true and previousRegistry=null');
        } catch (DomainException $e) {
            self::assertStringContainsString('previous_release_assets_missing', $e->getMessage());
        }

        $b1 = $this->compileFromRoot($ws, 'b1', 'b1', $out);
        $compactCss = $b1->assets->publicAssetsDir . '/../public' . $b1->assets->entries['studio.pickup-points:compact@1']['publicPath'];
        $compactCss = $out . '/b1/public' . $b1->assets->entries['studio.pickup-points:compact@1']['publicPath'];
        unlink($compactCss);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('release_asset_missing');
        BlockRegistry::fromCacheFile(
            $out . '/b1/bootstrap/cache/flex-blocks.php',
            $b1->rootMap,
            $b1->bladeCacheDir,
            $b1->assets->publicAssetsDir,
        );
    }

    public function testR1Defect02TruncatedCompiledBladeRejected(): void
    {
        $ws = $this->copyWorkspaceToTemp();
        $out = $this->tempDir . '/r1-02';
        $registry = $this->compileFromRoot($ws, 'b1', 'b1', $out);

        $firstKey = array_key_first($registry->compiledViews['public']);
        $compiledPath = $registry->compiledViewFile(RenderMode::Public, $firstKey);
        $firstLine = strtok((string) file_get_contents($compiledPath), "\n") . "\n";
        file_put_contents($compiledPath, $firstLine);

        try {
            (new RenderPage())->handle(
                new SiteContext('s1'),
                new PagePresentation('delivery', 'agency', [
                    new BlockPresentation('intro-2', 'core.text-media', 'default', 'main', $this->textMediaView('H', 'T')),
                ], $registry),
                RenderMode::Public,
            );
            self::fail('Expected compiled_view_mismatch when compiled Blade is truncated');
        } catch (DomainException $e) {
            self::assertStringContainsString('compiled_view_mismatch', $e->getMessage());
        }

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('compiled_view_mismatch');
        BlockRegistry::fromCacheFile(
            $out . '/b1/bootstrap/cache/flex-blocks.php',
            $registry->rootMap,
            $registry->bladeCacheDir,
            $registry->assets->publicAssetsDir,
        );
    }

    public function testR1Defect03RequiredSlotsFromContractAndCommentsIgnored(): void
    {
        // Baseline compatibility entry must expose provider contract requiredSlots, never [].
        $baseline = $this->compileDefaultRelease('b1-studio-1', 'b1', $this->tempDir . '/r1-03-base');
        self::assertSame(['title', 'address'], $baseline->compatibility[1]->expectedInputs['requiredSlots']);

        // Blade comments and wrong entity variables ($view->address instead of $point->address) must never satisfy requiredSlots.
        self::assertSame(['address'], TemplateGuard::missingRequiredSlots('{{-- $point->address --}} {{ $point->title }}', ['title', 'address'], ['point']));
        self::assertSame(['address'], TemplateGuard::missingRequiredSlots('{{ $point->title }} {{ $view->address ?? "" }}', ['title', 'address'], ['point']));

        // Renaming $point->address in local compact without baseSnapshots must fail with override path.
        $ws = $this->copyWorkspaceToTemp();
        $localCompact = $ws . '/projects/s1/blocks/studio.pickup-points/compact.blade.php';
        $originalLocalCompact = (string) file_get_contents($localCompact);
        file_put_contents(
            $localCompact,
            str_replace('$point->address', '$point->renamedStreet', $originalLocalCompact),
        );

        try {
            $this->compileFromRoot($ws, 'b1-missing-slot', 'b1', $this->tempDir . '/r1-03-rename');
            self::fail('Expected view_contract_mismatch when required slot is renamed in local override');
        } catch (DomainException $e) {
            self::assertStringContainsString('view_contract_mismatch', $e->getMessage());
            self::assertStringContainsString('blocks/studio.pickup-points/compact.blade.php', $e->getMessage());
        }

        // Replacing $point->address with $view->address ?? '' (wrong entity object) must fail with view_contract_mismatch.
        file_put_contents(
            $localCompact,
            str_replace('$point->address', '$view->address ?? ""', $originalLocalCompact),
        );
        try {
            $this->compileFromRoot($ws, 'b1-wrong-entity-slot', 'b1', $this->tempDir . '/r1-03-wrong-entity');
            self::fail('Expected view_contract_mismatch when $point->address is replaced by $view->address');
        } catch (DomainException $e) {
            self::assertStringContainsString('view_contract_mismatch', $e->getMessage());
            self::assertStringContainsString('missing_required_slot:address', $e->getMessage());
        }

        // Keeping old slot only in a Blade comment must also fail.
        file_put_contents(
            $localCompact,
            "{{-- \$point->address --}}\n<strong>{{ \$point->title }}</strong>\n",
        );
        try {
            $this->compileFromRoot($ws, 'b1-comment-slot', 'b1', $this->tempDir . '/r1-03-comment');
            self::fail('Expected view_contract_mismatch when slot is only in a Blade comment');
        } catch (DomainException $e) {
            self::assertStringContainsString('view_contract_mismatch', $e->getMessage());
        }

        // Package base view itself missing a declared required slot must also fail compilation.
        file_put_contents($localCompact, $originalLocalCompact);
        $pkgCompact = $ws . '/packages/studio-pickup/blocks/PickupPoints/views/compact.blade.php';
        file_put_contents(
            $pkgCompact,
            str_replace('$point->address', '$view->address ?? ""', (string) file_get_contents($pkgCompact)),
        );
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('view_contract_mismatch:missing_required_slot:address');
        $this->compileFromRoot($ws, 'b1-pkg-missing-slot', 'b1', $this->tempDir . '/r1-03-pkg');
    }

    public function testR1Defect04OrderedLineDiffAndUnverifiedBaseOrigin(): void
    {
        $pkgDefaultSrc = (string) file_get_contents($this->repoRoot . '/packages/studio-pickup/blocks/PickupPoints/views/default.blade.php');
        $pkgCompactSrc = (string) file_get_contents($this->repoRoot . '/packages/studio-pickup/blocks/PickupPoints/views/compact.blade.php');
        $baseline = $this->compileFromRoot(
            $this->repoRoot,
            'b1-studio-1',
            'b1',
            $this->tempDir . '/r1-04-base',
            baseSnapshots: [
                'b1' => [
                    'studio.pickup-points' => [
                        'default' => ['baseHash' => hash('sha256', $pkgDefaultSrc), 'source' => $pkgDefaultSrc],
                        'compact' => ['baseHash' => hash('sha256', $pkgCompactSrc), 'source' => $pkgCompactSrc],
                    ],
                ],
            ],
        );
        $compactCompat = $baseline->compatibility[1];
        self::assertTrue($compactCompat->baseAvailable);
        self::assertNotEmpty($compactCompat->sourceDiff['removed']);
        self::assertNotEmpty($compactCompat->sourceDiff['added']);
        self::assertSame('local_vs_base', $compactCompat->comparisons['baseToLocal']['kind']);
        self::assertNotEmpty($compactCompat->comparisons['baseToLocal']['operations']);

        // When baseRelease=b1 in both ReleaseInputs and override.json WITHOUT previousRegistry or baseSnapshots,
        // current package must NEVER be substituted as historical origin.
        $unverified = $this->compileDefaultRelease('b1-unverified', 'b1', $this->tempDir . '/r1-04-unverified');
        $unverifiedEntry = $unverified->compatibility[1];
        self::assertFalse($unverifiedEntry->baseAvailable);
        self::assertTrue($unverifiedEntry->requiresReview);
        self::assertSame('incomplete_base', $unverifiedEntry->status);
        self::assertSame('missing_base_snapshot', $unverifiedEntry->reason);
        self::assertFalse($unverifiedEntry->comparisons['baseToNew']['available']);
        self::assertFalse($unverifiedEntry->comparisons['baseToLocal']['available']);

        // Snapshot with ONLY baseHash (missing source text) must mark comparison unavailable and never substitute current source.
        $hashOnly = $this->compileFromRoot(
            $this->repoRoot,
            'b1-hash-only',
            'b1',
            $this->tempDir . '/r1-04-hash-only',
            baseSnapshots: [
                'b1' => [
                    'studio.pickup-points' => [
                        'default' => ['baseHash' => hash('sha256', $pkgDefaultSrc)],
                        'compact' => ['baseHash' => hash('sha256', $pkgCompactSrc)],
                    ],
                ],
            ],
        );
        $hashOnlyEntry = $hashOnly->compatibility[1];
        self::assertFalse($hashOnlyEntry->baseAvailable);
        self::assertSame('incomplete_base', $hashOnlyEntry->status);
        self::assertFalse($hashOnlyEntry->comparisons['baseToNew']['available']);
        self::assertFalse($hashOnlyEntry->comparisons['baseToLocal']['available']);

        // Unavailable baseRelease ('b0') must report incomplete_base + baseAvailable=false even if baseHash matches current file.
        $ws = $this->copyWorkspaceToTemp();
        $overridePath = $ws . '/projects/s1/blocks/studio.pickup-points/override.json';
        $json = json_decode((string) file_get_contents($overridePath), true, flags: JSON_THROW_ON_ERROR);
        $json['baseRelease'] = 'b0';
        file_put_contents($overridePath, json_encode($json, JSON_THROW_ON_ERROR));
        $incompleteReg = $this->compileFromRoot($ws, 'b1-b0', 'b1', $this->tempDir . '/r1-04-b0');
        $entry = $incompleteReg->compatibility[1];
        self::assertFalse($entry->baseAvailable);
        self::assertTrue($entry->requiresReview);
        self::assertSame('incomplete_base', $entry->status);

        // Wrong basePath must block compilation.
        $json['baseRelease'] = 'b1';
        $json['basePath'] = 'blocks/PickupPoints/views/wrong.blade.php';
        file_put_contents($overridePath, json_encode($json, JSON_THROW_ON_ERROR));
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('base_path_mismatch');
        $this->compileFromRoot($ws, 'b1-bad-path', 'b1', $this->tempDir . '/r1-04-path');
    }

    public function testR1Defect05FallbackVariantReachableViaCompileBlocks(): void
    {
        $ws = $this->copyWorkspaceToTemp();
        $defFile = $ws . '/packages/studio-pickup/blocks/PickupPoints/Definition.php';
        $className = 'FlexCMS\\R105Fallback\\Blocks\\PickupPoints\\Definition';
        $php = str_replace(
            [
                'namespace Studio\\Pickup\\Blocks\\PickupPoints;',
                "'compact' => ['view' => 'views/compact.blade.php', 'css' => ['assets/compact.css']],",
            ],
            [
                'namespace FlexCMS\\R105Fallback\\Blocks\\PickupPoints;',
                "'compact' => ['view' => 'views/compact.blade.php', 'css' => ['assets/compact.css']],\n                'legacy' => ['view' => null, 'allowFallback' => true],",
            ],
            (string) file_get_contents($defFile),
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
                ModuleManifest::make('studio/pickup')->components([$className]),
                $ws . '/packages/studio-pickup',
                'FlexCMS\\R105Fallback\\Blocks\\',
            ),
        ];

        $registry = $this->compileWithSources($ws, $sources, 'b1-fallback', 'b1', $this->tempDir . '/r1-05');
        $spec = $registry->require('studio.pickup-points');
        self::assertArrayNotHasKey('legacy', $spec->variants);
        self::assertTrue($spec->allowFallback['legacy']);
        self::assertContains('legacy', $spec->toEditorDescriptor()['allowedVariants']);

        $rendered = (new RenderPage())->handle(
            new SiteContext('s1'),
            new PagePresentation('delivery', 'agency', [
                new BlockPresentation('p1', 'studio.pickup-points', 'legacy', 'main', $this->pickupView('Пункты', [
                    ['title' => 'A', 'address' => 'B'],
                ])),
            ], $registry),
            RenderMode::Preview,
        );
        self::assertSame('theme', $rendered->trace[0]['layer']);
        self::assertSame('default', $rendered->trace[0]['variant']);
        self::assertTrue($rendered->trace[0]['fallback']);
    }

    public function testR1Defect06AssetReplacePreservesDepsAndRejectsInvalidTargets(): void
    {
        $ws = $this->copyWorkspaceToTemp();
        $overrideDir = $ws . '/projects/s1/blocks/studio.pickup-points';
        $overrideJsonPath = $overrideDir . '/override.json';
        $baseJson = json_decode((string) file_get_contents($overrideJsonPath), true, flags: JSON_THROW_ON_ERROR);

        // 1. Empty replace array must be rejected.
        $emptyReplace = $baseJson;
        $emptyReplace['assets'] = ['replace' => []];
        $emptyReplace['assetVersion'] = 1;
        file_put_contents($overrideJsonPath, json_encode($emptyReplace, JSON_THROW_ON_ERROR));
        try {
            $this->compileFromRoot($ws, 'b1-empty-rep', 'b1', $this->tempDir . '/r1-06-empty');
            self::fail('Expected invalid_override_assets for empty replace');
        } catch (DomainException $e) {
            self::assertStringContainsString('invalid_override_assets', $e->getMessage());
        }

        // 2. Unknown target must be rejected.
        file_put_contents($overrideDir . '/ghost.css', ".x{}\n");
        $unknownTarget = $baseJson;
        $unknownTarget['assets'] = ['replace' => ['ghost' => 'ghost.css']];
        $unknownTarget['assetVersion'] = 1;
        file_put_contents($overrideJsonPath, json_encode($unknownTarget, JSON_THROW_ON_ERROR));
        try {
            $this->compileFromRoot($ws, 'b1-unknown-rep', 'b1', $this->tempDir . '/r1-06-unknown');
            self::fail('Expected unknown_replace_target');
        } catch (DomainException $e) {
            self::assertStringContainsString('unknown_replace_target', $e->getMessage());
        }

        // 3. Shared base asset target ('list') cannot be replaced from a compact variant override.
        file_put_contents($overrideDir . '/local.css', ".pickup__list { color: #111; }\n");
        $sharedReplace = $baseJson;
        $sharedReplace['assets'] = ['replace' => ['list' => 'local.css']];
        $sharedReplace['assetVersion'] = 1;
        file_put_contents($overrideJsonPath, json_encode($sharedReplace, JSON_THROW_ON_ERROR));
        try {
            $this->compileFromRoot($ws, 'b1-shared-rep', 'b1', $this->tempDir . '/r1-06-shared');
            self::fail('Expected unsupported_replace_target when replacing shared base asset list from compact');
        } catch (DomainException $e) {
            self::assertStringContainsString('unsupported_replace_target:studio.pickup-points:list', $e->getMessage());
        }

        // 4. Non-CSS asset type for CSS target must be rejected.
        file_put_contents($overrideDir . '/not-css.js', "console.log(1);\n");
        $badType = $baseJson;
        $badType['assets'] = ['replace' => ['compact' => 'not-css.js']];
        $badType['assetVersion'] = 1;
        file_put_contents($overrideJsonPath, json_encode($badType, JSON_THROW_ON_ERROR));
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('incompatible_asset_type');
        $this->compileFromRoot($ws, 'b1-bad-type', 'b1', $this->tempDir . '/r1-06-type');
    }

    public function testR1Defect07ManifestDependencyOrderAndControlledJs(): void
    {
        // 1. Verify base->variant order in manifest.json.
        $registry = $this->compileDefaultRelease('b1-studio-1', 'b1', $this->tempDir . '/r1-07-order');
        $manifest = $registry->assets->manifest;
        $ids = array_column($manifest['assets'], 'id');
        self::assertSame(
            ['theme:agency', 'theme:showcase', 'studio.pickup-points:list', 'studio.pickup-points:compact'],
            $ids,
        );
        self::assertSame(['studio.pickup-points:list'], $manifest['assets'][3]['dependencies']);
        self::assertSame([], $manifest['javascript']);

        // Missing dependency in CollectAssets must be rejected.
        try {
            (new CollectAssets())->handle(
                $registry->assets,
                new \FlexCMS\Render\Data\SelectedViews('s1', 'agency', [
                    [
                        'instanceId' => 'broken',
                        'blockKey' => 'studio.pickup-points',
                        'layer' => 'package',
                        'variant' => 'compact',
                        'assetKeys' => ['studio.pickup-points:compact@1'],
                    ],
                ]),
            );
            self::fail('Expected missing_asset_dependency when compact is collected without list');
        } catch (DomainException $e) {
            self::assertStringContainsString('missing_asset_dependency:studio.pickup-points:compact:studio.pickup-points:list', $e->getMessage());
        }

        // 2. JS manifest format and CollectAssets deduplication can be verified on ReleaseAssets,
        //    while RenderMode::Public in T08 light MUST reject any view requiring JS.
        $ws = $this->copyWorkspaceToTemp();
        $jsPath = $ws . '/packages/studio-pickup/blocks/PickupPoints/assets/widget.js';
        file_put_contents($jsPath, "export function init(){}\n");
        $defFile = $ws . '/packages/studio-pickup/blocks/PickupPoints/Definition.php';
        $className = 'FlexCMS\\R107Widget\\Blocks\\PickupPoints\\Definition';
        $php = str_replace(
            [
                'namespace Studio\\Pickup\\Blocks\\PickupPoints;',
                "'compact' => ['view' => 'views/compact.blade.php', 'css' => ['assets/compact.css']],",
            ],
            [
                'namespace FlexCMS\\R107Widget\\Blocks\\PickupPoints;',
                "'compact' => ['view' => 'views/compact.blade.php', 'css' => ['assets/compact.css'], 'js' => ['assets/widget.js']],",
            ],
            (string) file_get_contents($defFile),
        );
        file_put_contents($defFile, $php);
        require_once $defFile;

        $sources = [
            new BlockPackageSource(ModuleManifest::make('flexcms/content')->components([TextMediaDefinition::class]), $ws . '/packages/content', 'FlexCMS\\Content\\Blocks\\'),
            new BlockPackageSource(ModuleManifest::make('studio/pickup')->components([$className]), $ws . '/packages/studio-pickup', 'FlexCMS\\R107Widget\\Blocks\\'),
        ];
        $jsReg = $this->compileWithSources($ws, $sources, 'b1-js', 'b1', $this->tempDir . '/r1-07-js');
        self::assertCount(1, $jsReg->assets->manifest['javascript']);
        self::assertSame('studio.pickup-points:widget', $jsReg->assets->manifest['javascript'][0]['id']);

        $collectedJs = (new CollectAssets())->handle(
            $jsReg->assets,
            new \FlexCMS\Render\Data\SelectedViews('s1', 'agency', [
                [
                    'instanceId' => 'p1',
                    'blockKey' => 'studio.pickup-points',
                    'layer' => 'package',
                    'variant' => 'compact',
                    'assetKeys' => ['studio.pickup-points:list@1', 'studio.pickup-points:compact@1'],
                    'jsKeys' => ['studio.pickup-points:widget@1'],
                ],
                [
                    'instanceId' => 'p2',
                    'blockKey' => 'studio.pickup-points',
                    'layer' => 'package',
                    'variant' => 'compact',
                    'assetKeys' => ['studio.pickup-points:list@1', 'studio.pickup-points:compact@1'],
                    'jsKeys' => ['studio.pickup-points:widget@1'],
                ],
            ]),
        );
        self::assertSame(['studio.pickup-points:widget'], $collectedJs->scriptIds());

        // T08v2-R1-04: Public render MUST fail with DomainException when selected view requires JS.
        try {
            (new RenderPage())->handle(
                new SiteContext('s1'),
                new PagePresentation('delivery', 'agency', [
                    new BlockPresentation('p1', 'studio.pickup-points', 'compact', 'main', $this->pickupView('A', [['title' => 'T', 'address' => 'A']])),
                    new BlockPresentation('p2', 'studio.pickup-points', 'compact', 'main', $this->pickupView('B', [['title' => 'T2', 'address' => 'A2']])),
                ], $jsReg),
                RenderMode::Public,
            );
            self::fail('Expected forbidden_public_js when rendering public page with required JS in T08 light');
        } catch (DomainException $e) {
            self::assertStringContainsString('forbidden_public_js', $e->getMessage());
        }

        // Missing declared JS must block build.
        unlink($jsPath);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('missing_file');
        $this->compileWithSources($ws, $sources, 'b1-js-missing', 'b1', $this->tempDir . '/r1-07-js-missing');
    }

    public function testR1Defect08DomOwnerParserHandlesSingleQuotesAndPageScope(): void
    {
        try {
            TemplateGuard::assertSingleDomOwnerInHtml(
                "<div data-widget-root='pickup'></div><div data-widget-root='pickup'></div>",
            );
            self::fail('Expected second_dom_owner for single-quoted attributes');
        } catch (DomainException $e) {
            self::assertSame('second_dom_owner:pickup', $e->getMessage());
        }

        try {
            TemplateGuard::assertSingleDomOwnerInHtml(
                '<div data-widget-root=pickup></div><div data-widget-root="pickup"></div>',
            );
            self::fail('Expected second_dom_owner for unquoted + double-quoted attributes');
        } catch (DomainException $e) {
            self::assertSame('second_dom_owner:pickup', $e->getMessage());
        }

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('second_dom_owner');
        TemplateGuard::assertSafeTemplate(
            "<div data-widget-root='a'></div><div data-widget-root='b'></div>",
            'widget.blade.php',
        );
    }

    public function testR1Defect09BladeIncludeAndEachForbiddenAtBuild(): void
    {
        foreach (["@include('missing.partial')", "@includeIf('x')", "@each('item', \$items, 'p')"] as $snippet) {
            $thrown = false;
            try {
                TemplateGuard::assertSafeTemplate($snippet, 'bad.blade.php');
            } catch (DomainException $e) {
                $thrown = true;
                self::assertStringContainsString('forbidden_template_construct', $e->getMessage());
            }
            self::assertTrue($thrown, "Expected rejection for {$snippet}");
        }

        $ws = $this->copyWorkspaceToTemp();
        file_put_contents($ws . '/projects/s1/blocks/studio.pickup-points/compact.blade.php', "@include('missing.partial')\n");
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('blade_include_forbidden');
        $this->compileFromRoot($ws, 'b1-include', 'b1', $this->tempDir . '/r1-09');
    }

    public function testR1Defect10CatalogScansGenuinelyInstrumented(): void
    {
        $registry = $this->compileDefaultRelease('b1-studio-1', 'b1', $this->tempDir . '/r1-10');

        // Verify PathGuard scan counter actually increments during directory scans (build-time).
        $beforeScan = PathGuard::directoryScanCount();
        PathGuard::resolveWithinRoot($this->repoRoot . '/packages/content', 'blocks/TextMedia/Definition.php', [$this->repoRoot . '/packages/content']);
        self::assertGreaterThan($beforeScan, PathGuard::directoryScanCount());

        // Verify full request path (fromCacheFile + RenderPage) executes ZERO scandir calls on both cold and repeat requests.
        PathGuard::resetDirectoryScanCount();
        $scansBeforeLoad = PathGuard::directoryScanCount();
        $reloaded = BlockRegistry::fromCacheFile(
            $this->tempDir . '/r1-10/bootstrap/cache/flex-blocks.php',
            $registry->rootMap,
            $registry->bladeCacheDir,
            $registry->assets->publicAssetsDir,
        );
        $page = new PagePresentation('delivery', 'agency', [
            new BlockPresentation('intro-2', 'core.text-media', 'default', 'main', $this->textMediaView('H', 'T')),
            new BlockPresentation('front-7', 'studio.pickup-points', 'compact', 'main', $this->pickupView('P', [['title' => 'A', 'address' => 'B']])),
        ], $reloaded);
        $renderer = new RenderPage();
        $first = $renderer->handle(new SiteContext('s1'), $page, RenderMode::Public);
        $totalScansColdIncludingLoad = PathGuard::directoryScanCount() - $scansBeforeLoad;
        $second = $renderer->handle(new SiteContext('s1'), $page, RenderMode::Public);
        self::assertSame(0, $totalScansColdIncludingLoad);
        self::assertSame(0, $first->catalogScans);
        self::assertSame(0, $second->catalogScans);
    }

    public function testR1Defect11ChecksumIndependentOfBuildDirectory(): void
    {
        $wsOne = $this->tempDir . '/build-path-one/repo';
        $wsTwo = $this->tempDir . '/build-path-two/repo';
        foreach (['packages/content', 'packages/studio-pickup', 'themes', 'projects'] as $rel) {
            $this->copyDir($this->repoRoot . '/' . $rel, $wsOne . '/' . $rel);
            $this->copyDir($this->repoRoot . '/' . $rel, $wsTwo . '/' . $rel);
        }

        $regOne = $this->compileFromRoot($wsOne, 'b1-studio-1', 'b1', $this->tempDir . '/out-one');
        $regTwo = $this->compileFromRoot($wsTwo, 'b1-studio-1', 'b1', $this->tempDir . '/out-two');

        self::assertSame($regOne->checksum, $regTwo->checksum);
        $cacheOne = (string) file_get_contents($this->tempDir . '/out-one/b1-studio-1/bootstrap/cache/flex-blocks.php');
        self::assertStringNotContainsString($wsOne, $cacheOne);
        self::assertStringNotContainsString($this->tempDir, $cacheOne);
    }

    public function testR1Defect12ImmutableReleaseAndAtomicStagingRollback(): void
    {
        $ws = $this->copyWorkspaceToTemp();
        $out = $this->tempDir . '/r1-12';
        $this->compileFromRoot($ws, 'b1-immutable', 'b1', $out);

        try {
            $this->compileFromRoot($ws, 'b1-immutable', 'b1', $out);
            self::fail('Expected release_already_exists when re-compiling same releaseId');
        } catch (DomainException $e) {
            self::assertStringContainsString('release_already_exists', $e->getMessage());
        }

        // Write failure during build must leave zero partial target artifacts or staging leftovers.
        $failOut = $this->tempDir . '/r1-12-fail';
        $cacheParentAsFile = $failOut . '/b1-fail/bootstrap/cache';
        mkdir(dirname($cacheParentAsFile), 0755, true);
        file_put_contents($cacheParentAsFile, 'not-a-directory');

        try {
            $this->compileFromRoot($ws, 'b1-fail', 'b1', $failOut);
            self::fail('Expected release_write_failed when cache parent path is a file');
        } catch (\Throwable $e) {
            self::assertStringContainsString('release_write_failed', $e->getMessage());
            self::assertDirectoryDoesNotExist($failOut . '/b1-fail/storage/framework/views/b1-fail');
            self::assertDirectoryDoesNotExist($failOut . '/b1-fail/public/assets/b1-fail');
            self::assertSame([], glob($failOut . '/b1-fail/storage/framework/views/.staging-*') ?: []);
            self::assertSame([], glob($failOut . '/b1-fail/public/assets/.staging-*') ?: []);
        }

        // Concurrent publication of two different releaseIds to the same --out cacheFile must detect conflict without overwrite.
        $raceOut = $this->tempDir . '/r1-12-race';
        $procA = new \Symfony\Component\Process\Process([
            PHP_BINARY,
            $this->repoRoot . '/tools/release/compile-blocks.php',
            '--fixtures',
            '--profile=cms',
            '--release=race-a',
            '--out=' . $raceOut,
        ]);
        $procB = new \Symfony\Component\Process\Process([
            PHP_BINARY,
            $this->repoRoot . '/tools/release/compile-blocks.php',
            '--fixtures',
            '--profile=cms',
            '--release=race-b',
            '--out=' . $raceOut,
        ]);
        $procA->start();
        $procB->start();
        $exitA = $procA->wait();
        $exitB = $procB->wait();

        self::assertTrue(
            ($exitA === 0 && $exitB !== 0) || ($exitB === 0 && $exitA !== 0),
            "Expected exactly one concurrent publisher to succeed (exitA={$exitA}, exitB={$exitB})",
        );
        $loserErr = $exitA !== 0 ? $procA->getErrorOutput() : $procB->getErrorOutput();
        self::assertStringContainsString('release_already_exists', $loserErr);

        $winnerOut = $exitA === 0 ? $procA->getOutput() : $procB->getOutput();
        $winnerJson = json_decode($winnerOut, true, flags: JSON_THROW_ON_ERROR);
        $winnerReg = BlockRegistry::fromCacheFile(
            $raceOut . '/bootstrap/cache/flex-blocks.php',
            [
                'pkg:flexcms/content' => $this->repoRoot . '/packages/content',
                'pkg:studio/pickup' => $this->repoRoot . '/packages/studio-pickup',
                'theme:agency' => $this->repoRoot . '/themes/agency',
                'theme:showcase' => $this->repoRoot . '/themes/showcase',
                'project:s1' => $this->repoRoot . '/projects/s1',
            ],
            $raceOut . '/storage/framework/views',
            $raceOut . '/public/assets',
        );
        self::assertSame($winnerJson['releaseId'], $winnerReg->releaseId);
        self::assertSame($winnerJson['checksum'], $winnerReg->checksum);
    }

    public function testR1Defect13StudioProfileAndProductionCliIntegration(): void
    {
        $cms = $this->compileWithSources($this->repoRoot, $this->defaultSources($this->repoRoot), 'r2-cms', 'b1', $this->tempDir . '/r1-13-cms', profile: 'cms');
        $studio = $this->compileWithSources($this->repoRoot, $this->defaultSources($this->repoRoot), 'r2-studio', 'b1', $this->tempDir . '/r1-13-studio', profile: 'studio');

        self::assertSame('cms', $cms->profile);
        self::assertSame('studio', $studio->profile);
        self::assertNotSame($cms->checksum, $studio->checksum);
        self::assertNotSame($cms->assets->themeAssets['agency']['sha256'], $studio->assets->themeAssets['agency']['sha256']);

        $cmsThemeCss = (string) file_get_contents($this->tempDir . '/r1-13-cms/public' . $cms->assets->themeAssets['agency']['publicPath']);
        $studioThemeCss = (string) file_get_contents($this->tempDir . '/r1-13-studio/public' . $studio->assets->themeAssets['agency']['publicPath']);
        self::assertStringContainsString(':root{--accent:#195354}', $cmsThemeCss);
        self::assertStringContainsString(':root{--accent:#3642aa}', $studioThemeCss);

        // 1. Production CLI without --t01-root / --t01-assets (and without --fixtures) MUST fail.
        $noT01Proc = new \Symfony\Component\Process\Process([
            PHP_BINARY,
            $this->repoRoot . '/tools/release/compile-blocks.php',
            '--profile=studio',
            '--release=r2-cli-no-t01',
            '--out=' . $this->tempDir . '/r1-13-no-t01',
        ]);
        $noT01Proc->run();
        self::assertNotSame(0, $noT01Proc->getExitCode());
        self::assertStringContainsString('--t01-root', $noT01Proc->getErrorOutput());

        // 2. Production CLI with tampered T01 composer.lock MUST fail lock verification.
        $t01Dir = $this->resolveRealT01Dir();
        $realHandoffPath = $t01Dir . '/handoff.json';
        $handoffData = json_decode((string) file_get_contents($realHandoffPath), true, flags: JSON_THROW_ON_ERROR);
        $realStudioTree = $handoffData['profiles']['studio']['tree'];
        $realStudioRoot = $t01Dir . '/clean/studio';
        $realStudioAssetsPath = $t01Dir . '/clean/profiles/studio/' . $realStudioTree . '/assets.json';
        $realThemeplyCssDir = $t01Dir . '/clean/theme/packages/css';

        $t01Fake = $this->tempDir . '/t01-studio-fake';
        mkdir($t01Fake . '/bootstrap', 0755, true);
        mkdir($t01Fake . '/public', 0755, true);
        mkdir($t01Fake . '/vendor/composer', 0755, true);
        copy($this->repoRoot . '/profiles/studio/composer.lock', $t01Fake . '/composer.lock');
        copy($realStudioRoot . '/vendor/composer/installed.json', $t01Fake . '/vendor/composer/installed.json');
        file_put_contents(
            $t01Fake . '/vendor/autoload.php',
            '<?php require ' . var_export($realStudioRoot . '/vendor/autoload.php', true) . ";\n",
        );
        $locks = json_decode((string) file_get_contents($this->repoRoot . '/profiles/locks.json'), true, flags: JSON_THROW_ON_ERROR);
        $themeCfg = json_decode((string) file_get_contents($this->repoRoot . '/profiles/theme.json'), true, flags: JSON_THROW_ON_ERROR);
        $wsCfg = json_decode((string) file_get_contents($this->repoRoot . '/profiles/workspace.json'), true, flags: JSON_THROW_ON_ERROR);
        file_put_contents($t01Fake . '/bootstrap/plan.json', json_encode([
            'profile' => 'studio',
            'modules' => ['axiomasoft/corex-media' => 'CoreX\\Media\\MediaModule'],
            'writers' => ['media' => 'axiomasoft/corex-media', 'access' => 'axiomasoft/corex-access'],
            'lock' => str_repeat('0', 64),
        ], JSON_THROW_ON_ERROR));
        $entryCss = ":root{--accent:{$themeCfg['variants']['studio']}}\n";
        $entrySha = hash('sha256', $entryCss);
        $entryName = "theme-{$entrySha}.css";
        file_put_contents($t01Fake . '/public/' . $entryName, $entryCss);
        file_put_contents($t01Fake . '/assets.json', json_encode([
            'commit' => $wsCfg['themeon']['commit'],
            'lock' => $themeCfg['lock'],
            'sourceSha256' => $themeCfg['sha256'],
            'variants' => $themeCfg['variants'],
            'entry' => $entryName,
            'sha256' => $entrySha,
        ], JSON_THROW_ON_ERROR));

        $badLockProc = new \Symfony\Component\Process\Process([
            PHP_BINARY,
            $this->repoRoot . '/tools/release/compile-blocks.php',
            '--profile=studio',
            '--release=r2-cli-bad-lock',
            '--t01-root=' . $t01Fake,
            '--t01-assets=' . $t01Fake . '/assets.json',
            '--t01-handoff=' . $realHandoffPath,
            '--themeply-dir=' . $this->repoRoot . '/tests/Fixtures/themeply/packages/css',
            '--out=' . $this->tempDir . '/r1-13-bad-lock',
        ]);
        $badLockProc->run();
        self::assertNotSame(0, $badLockProc->getExitCode());
        self::assertStringContainsString('lock verification failed', $badLockProc->getErrorOutput());

        // 3. T08v2-R1-01: Incomplete/fake T01 root (truncated plan, missing own vendor, missing installed.json, or missing --t01-handoff) MUST be rejected.
        $t01Incomplete = $this->tempDir . '/t01-studio-incomplete';
        $this->copyDir($t01Fake . '/bootstrap', $t01Incomplete . '/bootstrap');
        $this->copyDir($t01Fake . '/public', $t01Incomplete . '/public');
        copy($t01Fake . '/composer.lock', $t01Incomplete . '/composer.lock');
        copy($t01Fake . '/assets.json', $t01Incomplete . '/assets.json');
        file_put_contents($t01Incomplete . '/bootstrap/plan.json', json_encode([
            'profile' => 'studio',
            'modules' => ['axiomasoft/corex-media' => 'CoreX\\Media\\MediaModule'],
            'writers' => ['media' => 'axiomasoft/corex-media', 'access' => 'axiomasoft/corex-access'],
            'lock' => $locks['studio'],
        ], JSON_THROW_ON_ERROR));

        // 3a. Missing vendor/ in --t01-root must not fall back to cwd/repo vendor (even without --t01-handoff).
        $noVendorProc = new \Symfony\Component\Process\Process([
            PHP_BINARY,
            $this->repoRoot . '/tools/release/compile-blocks.php',
            '--profile=studio',
            '--release=r2-cli-no-vendor',
            '--t01-root=' . $t01Incomplete,
            '--t01-assets=' . $t01Incomplete . '/assets.json',
            '--t01-handoff=' . $realHandoffPath,
            '--themeply-dir=' . $this->repoRoot . '/tests/Fixtures/themeply/packages/css',
            '--out=' . $this->tempDir . '/r1-13-no-vendor',
        ]);
        $noVendorProc->run();
        self::assertNotSame(0, $noVendorProc->getExitCode());
        self::assertStringContainsString('vendor/autoload.php', $noVendorProc->getErrorOutput());

        // 3b. Present autoload.php without vendor/composer/installed.json must fail.
        mkdir($t01Incomplete . '/vendor', 0755, true);
        copy($t01Fake . '/vendor/autoload.php', $t01Incomplete . '/vendor/autoload.php');
        $noInstalledProc = new \Symfony\Component\Process\Process([
            PHP_BINARY,
            $this->repoRoot . '/tools/release/compile-blocks.php',
            '--profile=studio',
            '--release=r2-cli-no-installed',
            '--t01-root=' . $t01Incomplete,
            '--t01-assets=' . $t01Incomplete . '/assets.json',
            '--t01-handoff=' . $realHandoffPath,
            '--themeply-dir=' . $this->repoRoot . '/tests/Fixtures/themeply/packages/css',
            '--out=' . $this->tempDir . '/r1-13-no-installed',
        ]);
        $noInstalledProc->run();
        self::assertNotSame(0, $noInstalledProc->getExitCode());
        self::assertStringContainsString('installed.json', $noInstalledProc->getErrorOutput());

        // 3c. Truncated plan.json even with installed.json fails T01 handoff receipt check.
        mkdir($t01Incomplete . '/vendor/composer', 0755, true);
        copy($realStudioRoot . '/vendor/composer/installed.json', $t01Incomplete . '/vendor/composer/installed.json');
        $badHandoffProc = new \Symfony\Component\Process\Process([
            PHP_BINARY,
            $this->repoRoot . '/tools/release/compile-blocks.php',
            '--profile=studio',
            '--release=r2-cli-bad-handoff',
            '--t01-root=' . $t01Incomplete,
            '--t01-assets=' . $t01Incomplete . '/assets.json',
            '--t01-handoff=' . $realHandoffPath,
            '--themeply-dir=' . $this->repoRoot . '/tests/Fixtures/themeply/packages/css',
            '--out=' . $this->tempDir . '/r1-13-bad-handoff',
        ]);
        $badHandoffProc->run();
        self::assertNotSame(0, $badHandoffProc->getExitCode());
        self::assertStringContainsString('handoff receipt mismatch', $badHandoffProc->getErrorOutput());

        // 3d. Real T01 root without --t01-handoff must fail.
        $missingHandoffArgProc = new \Symfony\Component\Process\Process([
            PHP_BINARY,
            $this->repoRoot . '/tools/release/compile-blocks.php',
            '--profile=studio',
            '--release=r2-cli-missing-handoff-arg',
            '--t01-root=' . $realStudioRoot,
            '--t01-assets=' . $realStudioAssetsPath,
            '--themeply-dir=' . $realThemeplyCssDir,
            '--out=' . $this->tempDir . '/r1-13-missing-handoff-arg',
        ]);
        $missingHandoffArgProc->run();
        self::assertNotSame(0, $missingHandoffArgProc->getExitCode());
        self::assertStringContainsString('--t01-handoff', $missingHandoffArgProc->getErrorOutput());

        // 4. Positive production CLI integration on verified real T01 studio artifact + CSS SHA-256 verification.
        $realAssets = json_decode((string) file_get_contents($realStudioAssetsPath), true, flags: JSON_THROW_ON_ERROR);
        $expectedEntryCssSha = (string) hash_file('sha256', $realStudioRoot . '/public/' . $realAssets['entry']);
        self::assertSame($realAssets['sha256'], $expectedEntryCssSha);

        $cliOut = $this->tempDir . '/r1-13-cli';
        $proc = new \Symfony\Component\Process\Process([
            PHP_BINARY,
            $this->repoRoot . '/tools/release/compile-blocks.php',
            '--profile=studio',
            '--release=r2-cli-studio',
            '--t01-root=' . $realStudioRoot,
            '--t01-assets=' . $realStudioAssetsPath,
            '--t01-handoff=' . $realHandoffPath,
            '--themeply-dir=' . $realThemeplyCssDir,
            '--out=' . $cliOut,
        ]);
        $proc->mustRun();
        $cliJson = json_decode($proc->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('studio', $cliJson['profile']);
        self::assertSame('production', $cliJson['mode']);
        self::assertSame('#3642aa', $cliJson['accent']);
        self::assertSame($locks['studio'], $cliJson['t01Verified']['planLock']);
        self::assertSame($expectedEntryCssSha, $cliJson['t01Verified']['entryCssSha256']);
        self::assertStringStartsWith('c4081530', $cliJson['t01Verified']['entryCssSha256']);
        self::assertSame($studio->assets->themeAssets['agency']['sha256'], $cliJson['themeCss']['agency']['sha256']);
        self::assertFileExists($cliJson['cacheFile']);
        self::assertFileExists($cliJson['manifestPath']);

        // Also verify real T01 CMS production CLI succeeds and excludes studio project s1.
        $realCmsTree = $handoffData['profiles']['cms']['tree'];
        $realCmsRoot = $t01Dir . '/clean/cms';
        $realCmsAssetsPath = $t01Dir . '/clean/profiles/cms/' . $realCmsTree . '/assets.json';
        $cmsCliOut = $this->tempDir . '/r1-13-cli-cms';
        $cmsProc = new \Symfony\Component\Process\Process([
            PHP_BINARY,
            $this->repoRoot . '/tools/release/compile-blocks.php',
            '--profile=cms',
            '--release=r2-cli-cms',
            '--t01-root=' . $realCmsRoot,
            '--t01-assets=' . $realCmsAssetsPath,
            '--t01-handoff=' . $realHandoffPath,
            '--themeply-dir=' . $realThemeplyCssDir,
            '--out=' . $cmsCliOut,
        ]);
        $cmsProc->mustRun();
        $cmsCliJson = json_decode($cmsProc->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('cms', $cmsCliJson['profile']);
        self::assertSame('production', $cmsCliJson['mode']);
        self::assertSame($cms->assets->themeAssets['agency']['sha256'], $cmsCliJson['themeCss']['agency']['sha256']);
        $cmsRegLoaded = BlockRegistry::fromCacheFile(
            $cmsCliJson['cacheFile'],
            [
                'pkg:flexcms/content' => $this->repoRoot . '/packages/content',
                'pkg:studio/pickup' => $this->repoRoot . '/packages/studio-pickup',
                'theme:agency' => $this->repoRoot . '/themes/agency',
                'theme:showcase' => $this->repoRoot . '/themes/showcase',
            ],
            $cmsCliOut . '/storage/framework/views',
            $cmsCliOut . '/public/assets',
        );
        self::assertSame([], $cmsRegLoaded->projects);

        // 4. R2-04: CLI --previous-cache with --previous-source-root verifies b1 against b1's own sources even when b2 changes compact.blade.php.
        $b1Ws = $this->copyWorkspaceToTemp();
        $b2Ws = $this->copyWorkspaceToTemp();
        $pkgCompactB2 = $b2Ws . '/packages/studio-pickup/blocks/PickupPoints/views/compact.blade.php';
        file_put_contents($pkgCompactB2, str_replace('pickup__row', 'pickup__row pickup__row--v2', (string) file_get_contents($pkgCompactB2)));

        $b1Out = $this->tempDir . '/r2-04-b1';
        $b2Out = $this->tempDir . '/r2-04-b2';
        $b1Cli = new \Symfony\Component\Process\Process([
            PHP_BINARY,
            $this->repoRoot . '/tools/release/compile-blocks.php',
            '--fixtures',
            '--profile=studio',
            '--release=b1',
            '--source-root=' . $b1Ws,
            '--out=' . $b1Out,
        ]);
        $b1Cli->mustRun();

        // Without --previous-source-root, validating b1 against b2 source tree fails with registry_source_drift.
        $driftCli = new \Symfony\Component\Process\Process([
            PHP_BINARY,
            $this->repoRoot . '/tools/release/compile-blocks.php',
            '--fixtures',
            '--profile=studio',
            '--release=b2-drift',
            '--source-root=' . $b2Ws,
            '--previous-cache=' . $b1Out . '/bootstrap/cache/flex-blocks.php',
            '--previous-blade-dir=' . $b1Out . '/storage/framework/views',
            '--previous-assets-dir=' . $b1Out . '/public/assets',
            '--old-assets-required',
            '--out=' . $this->tempDir . '/r2-04-drift',
        ]);
        $driftCli->run();
        self::assertNotSame(0, $driftCli->getExitCode());
        self::assertStringContainsString('registry_source_drift', $driftCli->getErrorOutput());

        // With --previous-source-root pointing to b1's verified tree, b2 succeeds and records base_source_changed.
        $b2Cli = new \Symfony\Component\Process\Process([
            PHP_BINARY,
            $this->repoRoot . '/tools/release/compile-blocks.php',
            '--fixtures',
            '--profile=studio',
            '--release=b2',
            '--source-root=' . $b2Ws,
            '--previous-cache=' . $b1Out . '/bootstrap/cache/flex-blocks.php',
            '--previous-blade-dir=' . $b1Out . '/storage/framework/views',
            '--previous-assets-dir=' . $b1Out . '/public/assets',
            '--previous-source-root=' . $b1Ws,
            '--old-assets-required',
            '--out=' . $b2Out,
        ]);
        $b2Cli->mustRun();
        $b2Reg = BlockRegistry::fromCacheFile(
            $b2Out . '/bootstrap/cache/flex-blocks.php',
            [
                'pkg:flexcms/content' => $b2Ws . '/packages/content',
                'pkg:studio/pickup' => $b2Ws . '/packages/studio-pickup',
                'theme:agency' => $b2Ws . '/themes/agency',
                'theme:showcase' => $b2Ws . '/themes/showcase',
                'project:s1' => $b2Ws . '/projects/s1',
            ],
            $b2Out . '/storage/framework/views',
            $b2Out . '/public/assets',
        );
        self::assertTrue($b2Reg->compatibility[1]->baseAvailable);
        self::assertTrue($b2Reg->compatibility[1]->baseChanged);
        self::assertSame('review_required', $b2Reg->compatibility[1]->status);
    }

    public function testP2ServerRender24CardsAndPureArticle(): void
    {
        $out = $this->tempDir . '/p2-server';
        $registry = $this->compileDefaultRelease('b1-p2', 'b1', $out);
        $renderer = new RenderPage();

        // 1. PureArticle server render (cold load + warm repeat)
        PathGuard::resetDirectoryScanCount();
        $scansStart = PathGuard::directoryScanCount();
        $loadedRegistry = BlockRegistry::fromCacheFile(
            $out . '/bootstrap/cache/flex-blocks.php',
            $registry->rootMap,
            $registry->bladeCacheDir,
            $registry->assets->publicAssetsDir,
        );
        $articlePage = new PagePresentation('article-1', 'agency', [
            new BlockPresentation('art-1', 'core.text-media', 'default', 'main', $this->textMediaView('Статья', 'Чистый серверный HTML.')),
        ], $loadedRegistry);
        $articleCold = $renderer->handle(new SiteContext('s1'), $articlePage, RenderMode::Public);
        $coldArticleScans = PathGuard::directoryScanCount() - $scansStart;
        $articleWarm = $renderer->handle(new SiteContext('s1'), $articlePage, RenderMode::Public);

        self::assertSame(0, $coldArticleScans);
        self::assertSame(0, $articleWarm->catalogScans);
        self::assertSame([], $articleCold->assets->scripts);
        self::assertSame($articleCold->html, $articleWarm->html);
        self::assertStringNotContainsString('<script', $articleCold->html);

        // 2. 24-card PickupPoints server render (cold + warm repeat, 0 JS, 0 panel JS, 0 catalogScans)
        $cards24 = [];
        for ($i = 1; $i <= 24; ++$i) {
            $cards24[] = [
                'title' => "Пункт №{$i}",
                'address' => "Улица Примера, дом {$i}",
                'district' => 'Центральный',
            ];
        }
        $cardsPage = new PagePresentation('pickup-24', 'agency', [
            new BlockPresentation('pickup-24-1', 'studio.pickup-points', 'compact', 'main', $this->pickupView('24 пункта выдачи', $cards24)),
        ], $loadedRegistry);

        $scansCardsStart = PathGuard::directoryScanCount();
        $cardsCold = $renderer->handle(new SiteContext('s1'), $cardsPage, RenderMode::Public);
        $coldCardsScans = PathGuard::directoryScanCount() - $scansCardsStart;
        $cardsWarm = $renderer->handle(new SiteContext('s1'), $cardsPage, RenderMode::Public);

        self::assertSame(0, $coldCardsScans);
        self::assertSame(0, $cardsWarm->catalogScans);
        self::assertSame([], $cardsCold->assets->scripts);
        self::assertSame($cardsCold->html, $cardsWarm->html);
        self::assertSame(24, substr_count($cardsCold->html, 'class="pickup__row"'));
        self::assertStringNotContainsString('<script', $cardsCold->html);
        self::assertStringNotContainsString('wire:', $cardsCold->html);
    }

    /**
     * Runs C5 cases 1-10 through the real CompileBlocks + BuildLayers + RenderPage pipeline.
     *
     * @param array<string, mixed> $case
     */
    private function assertRealCompiledC5Case(array $case): void
    {
        $name = $case['name'];
        $ws = $this->copyWorkspaceToTemp();
        $out = $this->tempDir . '/real-c5-' . $name;

        // Clean existing overrides in temp workspace so we construct exact C5 layer layout.
        $this->removeDirectory($ws . '/projects/s1/blocks');
        $this->removeDirectory($ws . '/themes/agency/blocks');
        $this->removeDirectory($ws . '/themes/showcase/blocks');

        $pkgCompactPath = $ws . '/packages/studio-pickup/blocks/PickupPoints/views/compact.blade.php';
        $pkgDefaultPath = $ws . '/packages/studio-pickup/blocks/PickupPoints/views/default.blade.php';
        $pkgCompactSrc = (string) file_get_contents($pkgCompactPath);
        $pkgDefaultSrc = (string) file_get_contents($pkgDefaultPath);

        $available = $case['available'];
        $hasPkgCompact = in_array('package:compact', $available, true);
        if (!$hasPkgCompact) {
            unlink($pkgCompactPath);
        }

        // Build custom Definition for cases where package omits compact or declares fallback-only legacy.
        $defFile = $ws . '/packages/studio-pickup/blocks/PickupPoints/Definition.php';
        $nsSuffix = 'C5_' . preg_replace('/[^a-zA-Z0-9]/', '_', $name) . '_' . bin2hex(random_bytes(3));
        $defClass = "FlexCMS\\{$nsSuffix}\\Blocks\\PickupPoints\\Definition";
        $variantsPhp = "'default' => ['view' => 'views/default.blade.php', 'css' => []],";
        if ($hasPkgCompact) {
            $variantsPhp .= "\n                'compact' => ['view' => 'views/compact.blade.php', 'css' => ['assets/compact.css']],";
        } else {
            // Package omits compact.blade.php; compact remains an allowed declared variant for theme/project layers.
            $variantsPhp .= "\n                'compact' => ['view' => null, 'css' => ['assets/compact.css']],";
        }
        if ($case['requested'] === 'legacy') {
            $variantsPhp .= "\n                'legacy' => ['view' => null, 'allowFallback' => true],";
        }

        $defPhp = str_replace(
            [
                'namespace Studio\\Pickup\\Blocks\\PickupPoints;',
                "'default' => ['view' => 'views/default.blade.php', 'css' => []],\n                'compact' => ['view' => 'views/compact.blade.php', 'css' => ['assets/compact.css']],",
            ],
            [
                "namespace FlexCMS\\{$nsSuffix}\\Blocks\\PickupPoints;",
                $variantsPhp,
            ],
            (string) file_get_contents($defFile),
        );
        file_put_contents($defFile, $defPhp);
        require_once $defFile;

        $sources = [
            new BlockPackageSource(
                ModuleManifest::make('flexcms/content')->components([TextMediaDefinition::class]),
                $ws . '/packages/content',
                'FlexCMS\\Content\\Blocks\\',
            ),
            new BlockPackageSource(
                ModuleManifest::make('studio/pickup')->components([$defClass]),
                $ws . '/packages/studio-pickup',
                "FlexCMS\\{$nsSuffix}\\Blocks\\",
            ),
        ];

        $layerPaths = [
            'project' => ['dir' => $ws . '/projects/s1/blocks/studio.pickup-points', 'owner' => 'studio'],
            'theme' => ['dir' => $ws . '/themes/showcase/blocks/studio.pickup-points', 'owner' => 'showcase'],
            'parent' => ['dir' => $ws . '/themes/agency/blocks/studio.pickup-points', 'owner' => 'agency'],
        ];

        foreach ($available as $candidate) {
            [$layer, $variant] = explode(':', $candidate, 2);
            if ($layer === 'package') {
                continue;
            }
            $dir = $layerPaths[$layer]['dir'];
            mkdir($dir, 0755, true);
            $baseSrc = $variant === 'compact' ? $pkgCompactSrc : $pkgDefaultSrc;
            $viewContract = ($case['badContract'] ?? '') === $candidate ? 2 : 1;
            $assetsCfg = 'inherit';
            if (($case['missingAsset'] ?? '') === $candidate) {
                $assetsCfg = ['replace' => ['compact' => 'missing-style.css']];
            }
            file_put_contents($dir . "/{$variant}.blade.php", str_replace('pickup__list', "pickup__list pickup--{$layer}-{$variant}", $baseSrc));
            file_put_contents($dir . '/override.json', json_encode([
                'block' => 'studio.pickup-points',
                'variant' => $variant,
                'owner' => $layerPaths[$layer]['owner'],
                'baseRelease' => 'b1',
                'basePath' => "blocks/PickupPoints/views/{$variant}.blade.php",
                'baseHash' => hash('sha256', $baseSrc),
                'viewContract' => $viewContract,
                'assets' => $assetsCfg,
                'assetVersion' => 1,
            ], JSON_THROW_ON_ERROR));
        }

        if (isset($case['badContract']) || isset($case['missingAsset'])) {
            $thrown = false;
            try {
                $this->compileWithSources($ws, $sources, "b1-{$name}", 'b1', $out);
            } catch (DomainException $e) {
                $thrown = true;
                $expectedErr = isset($case['badContract']) ? 'view_contract_mismatch' : 'missing_file';
                self::assertStringContainsString($expectedErr, $e->getMessage(), "Real C5 {$name}");
            }
            self::assertTrue($thrown, "Expected compile failure for real C5 {$name}");
            return;
        }

        $registry = $this->compileWithSources($ws, $sources, "b1-{$name}", 'b1', $out);
        $layers = (new BuildLayers())->handle(new SiteContext('s1'), new ThemeSelection('showcase'), $registry);
        $pickupLayers = $layers->forBlock('studio.pickup-points');
        if ($hasPkgCompact) {
            self::assertArrayHasKey('compact', $pickupLayers['package'], "Real C5 {$name}");
        } else {
            self::assertArrayNotHasKey('compact', $pickupLayers['package'], "Real C5 {$name} package must omit compact");
            self::assertArrayNotHasKey('compact', $registry->require('studio.pickup-points')->variants);
            self::assertArrayHasKey('compact', $registry->require('studio.pickup-points')->allowFallback);
        }

        $renderer = new RenderPage();

        if (!str_contains($case['expect'], ':')) {
            $thrown = false;
            try {
                $renderer->handle(
                    new SiteContext('s1'),
                    new PagePresentation('p', 'showcase', [
                        new BlockPresentation('b1', 'studio.pickup-points', $case['requested'], 'main', $this->pickupView('P', [['title' => 'T', 'address' => 'A']])),
                    ], $registry),
                    RenderMode::Preview,
                );
            } catch (DomainException $e) {
                $thrown = true;
                self::assertStringContainsString($case['expect'], $e->getMessage(), "Real C5 {$name}");
            }
            self::assertTrue($thrown, "Expected render error {$case['expect']} for real C5 {$name}");
            return;
        }

        $rendered = $renderer->handle(
            new SiteContext('s1'),
            new PagePresentation('p', 'showcase', [
                new BlockPresentation('b1', 'studio.pickup-points', $case['requested'], 'main', $this->pickupView('P', [['title' => 'T', 'address' => 'A']])),
            ], $registry),
            RenderMode::Preview,
        );
        [$expLayer, $expVariant] = explode(':', $case['expect'], 2);
        self::assertSame($expLayer, $rendered->trace[0]['layer'], "Real C5 {$name} layer");
        self::assertSame($expVariant, $rendered->trace[0]['variant'], "Real C5 {$name} variant");
        self::assertSame($case['fallback'] ?? false, $rendered->trace[0]['fallback'], "Real C5 {$name} fallback");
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
        string $profile = 'cms',
        bool $includeProjects = true,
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
            $profile,
            $includeProjects,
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
        string $profile = 'cms',
        bool $includeProjects = true,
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
            $profile,
            $includeProjects,
        );

        $policy = new \FlexCMS\Render\BlockCompilePolicy(
            $profile === 'store' ? [] : ['Commerz\\', 'FlexStore\\Storefront\\'],
        );

        return (new CompileBlocks(policy: $policy))->handle($inputs);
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
        string $profile = 'cms',
        bool $includeProjects = true,
    ): ReleaseInputs {
        $themeJson = json_decode((string) file_get_contents($this->repoRoot . '/profiles/theme.json'), true, flags: JSON_THROW_ON_ERROR);
        $workspaceJson = json_decode((string) file_get_contents($this->repoRoot . '/profiles/workspace.json'), true, flags: JSON_THROW_ON_ERROR);
        $themeplyCssDir = getenv('THEMEPLY_CSS_DIR') ?: ($this->repoRoot . '/tests/Fixtures/themeply/packages/css');
        $resolvedPublicAssets = $publicAssetsDir ?? ($outDir . '/public/assets');

        return new ReleaseInputs(
            releaseId: $releaseId,
            baseRelease: $baseRelease,
            profile: $profile,
            sources: $sources,
            themes: [$root . '/themes/agency', $root . '/themes/showcase'],
            projects: $includeProjects ? ['s1' => $root . '/projects/s1'] : [],
            allowedRoots: [
                $root . '/packages/content',
                $root . '/packages/studio-pickup',
                $root . '/themes',
                $root . '/projects',
            ],
            cacheFile: $outDir . '/bootstrap/cache/flex-blocks.php',
            bladeCacheDir: $outDir . '/storage/framework/views',
            publicAssetsDir: $resolvedPublicAssets,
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

    private function resolveRealT01Dir(): string
    {
        $candidates = array_values(array_filter([
            getenv('T01_HANDOFF_DIR') ?: null,
            dirname((string) getcwd()),
            '/tmp/flexcms-w1/T01-r2',
            '/t01',
        ]));

        foreach ($candidates as $candidate) {
            if (is_file($candidate . '/handoff.json') && is_dir($candidate . '/clean/studio')) {
                return $candidate;
            }
        }

        self::fail('Unable to locate real T01 handoff directory (checked T01_HANDOFF_DIR, dirname(cwd), /tmp/flexcms-w1/T01-r2, /t01)');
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
