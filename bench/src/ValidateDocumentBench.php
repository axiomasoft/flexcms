<?php

declare(strict_types=1);

namespace FlexCMS\Bench;

use Examples\PickupDemo\Blocks\PickupPoints\Definition as PickupDefinition;
use FilesystemIterator;
use FlexCMS\Access\GuestPrincipal;
use FlexCMS\Blocks\BlocksModule;
use FlexCMS\Blocks\TextMedia\Definition as TextMediaDefinition;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\SectionBody;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Documents\ValidateDocument;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Render\BlockCompilePolicy;
use FlexCMS\Render\CompileBlocks;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\ReleaseInputs;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use PhpBench\Attributes\AfterMethods;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tenant\Enums\IsolationMode;

#[BeforeMethods('setUp')]
#[AfterMethods('tearDown')]
final class ValidateDocumentBench
{
    private string $tempDir = '';

    private ?ValidateDocument $validator = null;

    private ?ExecutionContext $scope = null;

    private ?Principal $viewer = null;

    private ?DraftDocument $pageDocument = null;

    private ?DraftDocument $sectionDocument = null;

    /** @var array<string, array<string, mixed>> */
    private array $themeDefaults = [];

    public function setUp(): void
    {
        $repoRoot = dirname(__DIR__, 2);
        if (! class_exists(TextMediaDefinition::class)) {
            require_once $repoRoot.'/packages/blocks/blocks/TextMedia/Definition.php';
        }
        if (! class_exists(PickupDefinition::class)) {
            require_once $repoRoot.'/examples/studio-pickup-demo/blocks/PickupPoints/Definition.php';
        }

        $this->tempDir = sys_get_temp_dir().'/flexcms-bench-validate-'.bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);

        $themeJson = json_decode((string) file_get_contents($repoRoot.'/config/platform/theme.json'), true, flags: JSON_THROW_ON_ERROR);
        $workspaceJson = json_decode((string) file_get_contents($repoRoot.'/config/platform/workspace.json'), true, flags: JSON_THROW_ON_ERROR);
        $themeplyDir = $repoRoot.'/tests/Fixtures/themeply/packages/css';

        $registry = (new CompileBlocks(policy: new BlockCompilePolicy(['Commerz\\', 'FlexStore\\'])))->handle(
            new ReleaseInputs(
                releaseId: 'bench-validate-1',
                baseRelease: 'b1',
                profile: 'cms',
                sources: [
                    new BlockPackageSource(
                        (new BlocksModule)->manifest(),
                        $repoRoot.'/packages/blocks',
                        'FlexCMS\\Blocks\\',
                    ),
                    new BlockPackageSource(
                        ModuleManifest::make('examples/studio-pickup-demo')->title('Studio Pickup')->components([PickupDefinition::class]),
                        $repoRoot.'/examples/studio-pickup-demo',
                        'Examples\\PickupDemo\\Blocks\\',
                    ),
                ],
                themes: [$repoRoot.'/themes/agency', $repoRoot.'/themes/showcase'],
                projects: ['s1' => $repoRoot.'/examples/studio-pickup-demo/studio/s1'],
                allowedRoots: [
                    $repoRoot.'/packages/blocks',
                    $repoRoot.'/examples/studio-pickup-demo',
                    $repoRoot.'/themes',
                ],
                cacheFile: $this->tempDir.'/bootstrap/cache/flex-blocks.php',
                bladeCacheDir: $this->tempDir.'/storage/framework/views',
                publicAssetsDir: $this->tempDir.'/public/assets',
                themeply: [
                    'commit' => $workspaceJson['themeon']['commit'],
                    'lock' => $themeJson['lock'],
                    'export' => './reset.css',
                    'sourceSha256' => $themeJson['sha256'],
                    'packageJsonPath' => $themeplyDir.'/package.json',
                    'distDir' => $themeplyDir.'/dist',
                    'variants' => $themeJson['variants'],
                ],
            ),
        );

        $sharedSections = [
            'sec-base' => ['values' => ['limit' => 4, 'heading' => 'Базовый заголовок']],
            'sec-city' => ['values' => ['preset' => 'sec-base', 'limit' => 6]],
        ];

        $this->validator = new ValidateDocument(registry: $registry, sharedSections: $sharedSections);

        $this->scope = new ExecutionContext(
            installationId: 'inst-bench',
            tenantId: 'acc-bench',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('acc-bench', 'site', 's1'),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('b', 64),
        );
        $this->viewer = GuestPrincipal::instance();

        $placements = [];
        for ($i = 1; $i <= 6; $i++) {
            $placements[] = new Placement(
                instance: "tm-{$i}",
                type: 'core.text-media',
                schemaVersion: 1,
                variant: 'default',
                preset: 'sec-base',
                overrides: [
                    'heading' => "Секция {$i}",
                    'text' => 'Описание блока для проверки схемы, слотов и ограничений безопасности.',
                ],
            );
            $placements[] = new Placement(
                instance: "pp-{$i}",
                type: 'studio.pickup-points',
                schemaVersion: 1,
                variant: ($i % 2 === 0) ? 'compact' : 'default',
                preset: 'sec-city',
                overrides: [
                    'collection' => 'city',
                    'limit' => ($i % 6) + 2,
                ],
            );
        }

        $this->pageDocument = new DraftDocument(
            format: 1,
            schemaVersion: 1,
            kind: NodeKind::Page,
            key: new DocumentKey($this->scope(), 'home', 'ru'),
            version: 3,
            baseRevision: 2,
            body: new PageBody(
                parentId: null,
                slug: 'home',
                seo: ['title' => 'Главная', 'description' => 'Описание страницы', 'index' => true],
                slots: [
                    'main' => new Slot('main', $placements),
                ],
            ),
        );

        $this->sectionDocument = new DraftDocument(
            format: 1,
            schemaVersion: 1,
            kind: NodeKind::Section,
            key: new DocumentKey($this->scope(), 'sec-custom', 'ru'),
            version: 1,
            baseRevision: null,
            body: new SectionBody([
                'preset' => 'sec-city',
                'limit' => 8,
                'heading' => 'Общая секция',
            ]),
        );

        $this->themeDefaults = [
            'studio.pickup-points' => ['limit' => 4, 'collection' => 'city'],
        ];
    }

    public function tearDown(): void
    {
        if ($this->tempDir === '' || ! is_dir($this->tempDir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tempDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if ($item instanceof \SplFileInfo) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
        }
        @rmdir($this->tempDir);
    }

    #[Revs(50)]
    #[Iterations(5)]
    public function benchValidatePageDocument(): void
    {
        $this->validator()->handle(
            scope: $this->scope(),
            viewer: $this->viewer(),
            document: $this->pageDocument(),
            themeDefaultsByBlock: $this->themeDefaults,
        );
    }

    #[Revs(100)]
    #[Iterations(5)]
    public function benchValidateSectionDocument(): void
    {
        $this->validator()->handle(
            scope: $this->scope(),
            viewer: $this->viewer(),
            document: $this->sectionDocument(),
        );
    }

    private function validator(): ValidateDocument
    {
        return $this->validator ?? throw new \LogicException('Benchmark not initialized.');
    }

    private function scope(): ExecutionContext
    {
        return $this->scope ?? throw new \LogicException('Benchmark not initialized.');
    }

    private function viewer(): Principal
    {
        return $this->viewer ?? throw new \LogicException('Benchmark not initialized.');
    }

    private function pageDocument(): DraftDocument
    {
        return $this->pageDocument ?? throw new \LogicException('Benchmark not initialized.');
    }

    private function sectionDocument(): DraftDocument
    {
        return $this->sectionDocument ?? throw new \LogicException('Benchmark not initialized.');
    }
}
