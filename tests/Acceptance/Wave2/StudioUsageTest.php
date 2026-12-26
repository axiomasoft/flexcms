<?php

declare(strict_types=1);

namespace Tests\Acceptance\Wave2;

use CoreX\Context\Data\PhysicalBinding;
use FlexCMS\Content\ContentModule;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\NodeKind;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Placement;
use FlexCMS\Content\Documents\Slot;
use FlexCMS\Content\Documents\ValidatedDocument;
use FlexCMS\Release\LocalAutoload;
use FlexCMS\Render\CompileBlocks;
use FlexCMS\Render\Data\BlockPackageSource;
use FlexCMS\Render\Data\ReleaseInputs;
use FlexCMS\SchemaTool\Studio\StudioUsage;
use FlexCMS\Sites\SiteScope;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

if (! class_exists(ContentModule::class)) {
    require_once dirname(__DIR__, 3).'/tools/release/LocalAutoload.php';
    LocalAutoload::register(dirname(__DIR__, 3));
}
require_once dirname(__DIR__, 3).'/tools/schema/studio/StudioUsage.php';

final class StudioUsageTest extends TestCase
{
    private string $root;

    private string $temp;

    private StudioUsage $tool;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 3);
        $this->temp = sys_get_temp_dir().'/studio-usage-'.bin2hex(random_bytes(6));
        mkdir($this->temp);
        $this->tool = new StudioUsage;
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->temp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            ($file->isDir() && ! $file->isLink()) ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->temp);
    }

    private function description(): array
    {
        return StudioUsage::json($this->root.'/tools/schema/studio/pickup.description.json');
    }

    private function cli(array $args): Process
    {
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=512M', $this->root.'/tools/schema/studio/usage.php', ...$args]);
        $process->run();

        return $process;
    }

    public function test_generation_conflict_missing_source_and_repeat_without_source_changes(): void
    {
        $source = $this->root.'/tools/schema/studio/pickup.description.json';
        $before = hash_file('sha256', $source);
        $missingApp = new Process([PHP_BINARY, '-d', 'memory_limit=512M', $this->root.'/tools/schema/studio/usage.php',
            'generate', $source, 'compact', $this->temp], $this->temp);
        $missingApp->run();
        self::assertSame(1, $missingApp->getExitCode());
        self::assertStringContainsString('missing vendor/autoload.php', $missingApp->getErrorOutput());
        self::assertSame(['.', '..'], scandir($this->temp));
        $restricted = $this->description();
        $restricted['fields']['privateField'] = ['type' => 'text', 'allowedLayers' => ['schema']];
        mkdir($this->temp.'/filtered');
        $this->tool->generate($restricted, 'compact', $this->temp.'/filtered');
        $generated = StudioUsage::json($this->temp.'/filtered/block.json');
        self::assertArrayNotHasKey('privateField', $generated['fields']);
        self::assertArrayHasKey('afterId', $generated['fields']);
        foreach (glob($this->temp.'/filtered/*') as $file) {
            unlink($file);
        }
        rmdir($this->temp.'/filtered');
        $args = ['generate', $source, 'compact', $this->temp];
        $first = $this->cli($args);
        self::assertSame(0, $first->getExitCode(), $first->getErrorOutput());
        $hashes = [];
        foreach (glob($this->temp.'/*') as $file) {
            $hashes[basename($file)] = hash_file('sha256', $file);
        }
        self::assertCount(3, $hashes);
        self::assertStringContainsString('function describe()', file_get_contents($this->temp.'/Definition.php'));
        self::assertStringContainsString('$point->address', file_get_contents($this->temp.'/compact.blade.php'));
        self::assertSame(1, $this->cli($args)->getExitCode());
        foreach ($hashes as $name => $hash) {
            self::assertSame($hash, hash_file('sha256', $this->temp.'/'.$name));
            unlink($this->temp.'/'.$name);
        }
        self::assertSame(1, $this->cli(['generate', $this->temp.'/missing.php', 'compact', $this->temp])->getExitCode());
        self::assertSame(['.', '..'], scandir($this->temp));
        self::assertSame(1, $this->cli(['generate', $source, 'unknown', $this->temp])->getExitCode());
        self::assertSame(['.', '..'], scandir($this->temp));
        self::assertSame(0, $this->cli($args)->getExitCode());
        foreach ($hashes as $name => $hash) {
            self::assertSame($hash, hash_file('sha256', $this->temp.'/'.$name));
        }
        self::assertSame($before, hash_file('sha256', $source));
    }

    public function test_usage_keeps_two_instances_and_shared_section_and_excludes_foreign_payload(): void
    {
        $id = '00000000-0000-7000-8000-000000000001';
        $scope = new SiteScope($id, $id, null, $id, 'ru', new PhysicalBinding($id, $id, 1, $id, str_repeat('a', 64)), 1, null);
        $document = new DraftDocument(1, 1, NodeKind::Page, new DocumentKey($scope, 'delivery', 'ru'), 1, null,
            new PageBody(null, 'delivery', [], ['main' => new Slot('main', [
                new Placement('first', 'studio.pickup-points', 1, 'compact', overrides: ['collection' => 'city']),
                new Placement('second', 'studio.pickup-points', 1, 'compact', 'shared-delivery'),
            ])]));
        $export = $this->tool->exportDocument('s1', $scope, new ValidatedDocument($document, $document->canonicalHash()));
        self::assertCount(2, $export['references']);
        $report = $this->tool->report($this->description(), ['documents' => [$export,
            ['project' => 's2', 'placements' => 'unreadable foreign payload']], 'copies' => [['project' => 's2']]], 's1', 'limit', $this->root);
        self::assertCount(2, $report['placements']);
        self::assertSame(['first'], $report['placements'][0]['location']['instanceChain']);
        self::assertSame(['second'], $report['placements'][1]['location']['instanceChain']);
        self::assertSame('shared-delivery', $report['sharedSections'][0]['reference']['target']);
        self::assertSame([], $report['copies']);
    }

    public function test_generated_compact_connects_to_compile_blocks_with_default(): void
    {
        $directory = $this->temp.'/package/blocks/studio_scaffold_contract';
        mkdir($directory, 0755, true);
        $description = $this->description();
        $description['key'] = 'studio.scaffold-contract';
        $this->tool->generate($description, 'compact', $directory);
        // Only this test's freshly generated Definition is loaded, never discovered input PHP.
        require $directory.'/Definition.php';
        $class = 'Studio\\Generated\\studio_scaffold_contract\\Definition';
        $native = $class::describe();
        self::assertArrayHasKey('default', $native['variants']);
        self::assertArrayHasKey('compact', $native['variants']);
        $json = StudioUsage::json($directory.'/block.json');
        foreach (['default', 'compact'] as $variant) {
            self::assertSame($native['variants'][$variant]['view'], $json['variants'][$variant]['view']);
            self::assertFileExists($directory.'/'.$native['variants'][$variant]['view']);
        }
        $theme = StudioUsage::json($this->root.'/profiles/theme.json');
        $css = $this->root.'/tests/Fixtures/themeply/packages/css';
        $registry = (new CompileBlocks)->handle(new ReleaseInputs(
            releaseId: 't29-scaffold', baseRelease: 'b1', profile: getenv('PROFILE') ?: 'cms',
            sources: [new BlockPackageSource(
                ModuleManifest::make('studio/scaffold')->components([$class]),
                $this->temp.'/package', 'Studio\\Generated\\',
            )],
            themes: [], projects: [], allowedRoots: [$this->temp.'/package'],
            cacheFile: $this->temp.'/build/cache.php', bladeCacheDir: $this->temp.'/build/views',
            publicAssetsDir: $this->temp.'/build/assets',
            themeply: ['sourceSha256' => $theme['sha256'], 'packageJsonPath' => $css.'/package.json',
                'distDir' => $css.'/dist', 'variants' => $theme['variants']],
        ));
        $registry->verifyIntegrity();
        $spec = $registry->require($description['key']);
        self::assertSame(['default', 'compact'], array_keys($spec->variants));
        self::assertFalse($spec->allowFallback['compact']);
        self::assertSame(['title', 'address'], $spec->requiredSlotsFor('default'));
        self::assertSame(['title', 'address'], $spec->requiredSlotsFor('compact'));
    }

    public function test_report_rejects_incomplete_required_slots_with_unchanged_s1_sources(): void
    {
        $base = 'packages/studio-pickup/blocks/PickupPoints/views/compact.blade.php';
        copy($this->root.'/'.$base, $this->temp.'/base.blade.php');
        copy($this->root.'/projects/s1/blocks/studio.pickup-points/compact.blade.php', $this->temp.'/local.blade.php');
        $metadata = StudioUsage::json($this->root.'/projects/s1/blocks/studio.pickup-points/override.json');
        $export = ['documents' => [], 'copies' => [['project' => 's1', 'layer' => 'project',
            'metadata' => 'override.json', 'template' => 'local.blade.php',
            'previousBase' => 'base.blade.php', 'currentBase' => 'base.blade.php']]];
        $metadata['requiredSlots'] = ['title'];
        file_put_contents($this->temp.'/override.json', json_encode($metadata));
        $copy = $this->tool->report($this->description(), $export, 's1', 'limit', $this->temp)['copies'][0]['compatibility'];
        self::assertSame('view_contract_mismatch', $copy['status']);
        self::assertFalse($copy['compatible']);
        self::assertStringContainsString('declared_slots_missing:address', $copy['reason']);
        self::assertFalse($copy['baseChanged']);
        self::assertSame(1, $copy['viewContract']);
        self::assertSame([], $copy['expectedInputs']['missingSlots']);
        // Match CompileBlocks normalization of associative metadata declarations.
        $metadata['requiredSlots'] = ['heading' => 'title', 'location' => 'address'];
        file_put_contents($this->temp.'/override.json', json_encode($metadata));
        $copy = $this->tool->report($this->description(), $export, 's1', 'limit', $this->temp)['copies'][0]['compatibility'];
        self::assertSame('compatible', $copy['status']);
    }

    public function test_direct_check_override_two_layers_and_real_s1_example(): void
    {
        $base = 'packages/studio-pickup/blocks/PickupPoints/views/compact.blade.php';
        $metadata = 'projects/s1/blocks/studio.pickup-points/override.json';
        $template = 'projects/s1/blocks/studio.pickup-points/compact.blade.php';
        $before = array_map(fn ($p) => hash_file('sha256', $this->root.'/'.$p), [$base, $metadata, $template]);
        $copies = [
            ['project' => 's1', 'layer' => 'project', 'metadata' => $metadata, 'template' => $template, 'previousBase' => $base, 'currentBase' => $base],
            ['project' => 's1', 'layer' => 'theme', 'metadata' => 'themes/agency/blocks/studio.pickup-points/override.json',
                'template' => 'themes/agency/blocks/studio.pickup-points/default.blade.php',
                'previousBase' => 'packages/studio-pickup/blocks/PickupPoints/views/default.blade.php',
                'currentBase' => 'packages/studio-pickup/blocks/PickupPoints/views/default.blade.php'],
        ];
        $export = ['documents' => [], 'copies' => $copies];
        $report = $this->tool->report($this->description(), $export, 's1', 'limit', $this->root);
        self::assertCount(2, $report['copies']);
        $example = $this->cli(['report', $this->root.'/tools/schema/studio/pickup.description.json',
            $this->root.'/tools/schema/studio/pickup.export.json', 's1', 'limit', $this->root]);
        self::assertSame(0, $example->getExitCode(), $example->getErrorOutput());
        $exampleReport = json_decode($example->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(2, $exampleReport['placements']);
        self::assertCount(1, $exampleReport['copies']);
        foreach ($exampleReport['copies'] as $copy) {
            self::assertSame('compatible', $copy['compatibility']['status']);
            self::assertSame('b1', $copy['compatibility']['baseRelease']);
        }
        foreach ($report['copies'] as $copy) {
            self::assertSame('compatible', $copy['compatibility']['status']);
            self::assertSame('b1', $copy['compatibility']['baseRelease']);
            self::assertTrue($copy['compatibility']['comparisons']['baseToLocal']['available']);
        }
        $new = $this->temp.'/new.blade.php';
        file_put_contents($new, str_replace('pickup__row', 'pickup__row--next', file_get_contents($this->root.'/'.$base)));
        // Keep all fixture inputs under the source root used for the inspection.
        foreach (['old.blade.php' => $base, 'local.blade.php' => $template, 'override.json' => $metadata] as $name => $source) {
            copy($this->root.'/'.$source, $this->temp.'/'.$name);
        }
        $export['copies'] = [['project' => 's1', 'layer' => 'project', 'metadata' => 'override.json',
            'template' => 'local.blade.php', 'previousBase' => 'old.blade.php', 'currentBase' => 'new.blade.php']];
        $changed = $this->tool->report($this->description(), $export, 's1', 'limit', $this->temp)['copies'][0]['compatibility'];
        self::assertTrue($changed['baseChanged']);
        self::assertSame('review_required', $changed['status']);
        self::assertNotEmpty($changed['comparisons']['baseToNew']['added']);
        $description = $this->description();
        $description['viewContract'] = 2;
        $incompatible = $this->tool->report($description, $export, 's1', 'limit', $this->temp)['copies'][0]['compatibility'];
        self::assertFalse($incompatible['compatible']);
        self::assertSame(1, $incompatible['viewContract']);
        self::assertSame(2, $incompatible['expectedInputs']['viewContract']);
        file_put_contents($this->temp.'/description.json', json_encode($description));
        file_put_contents($this->temp.'/export.json', json_encode($export));
        $cli = $this->cli(['report', $this->temp.'/description.json', $this->temp.'/export.json', 's1', 'limit', $this->temp]);
        self::assertSame(0, $cli->getExitCode(), $cli->getErrorOutput());
        self::assertSame('view_contract_mismatch', json_decode($cli->getOutput(), true)['copies'][0]['compatibility']['status']);
        self::assertSame($before, array_map(fn ($p) => hash_file('sha256', $this->root.'/'.$p), [$base, $metadata, $template]));
    }

    public function test_inspection_does_not_execute_php_and_rejects_escaping_sources(): void
    {
        $source = 'packages/studio-pickup/blocks/PickupPoints/views/compact.blade.php';
        copy($this->root.'/'.$source, $this->temp.'/base.blade.php');
        copy($this->root.'/projects/s1/blocks/studio.pickup-points/override.json', $this->temp.'/override.json');
        file_put_contents($this->temp.'/local.blade.php', '<?php throw new \RuntimeException("must not execute"); ?>');
        $copy = ['project' => 's1', 'layer' => 'project', 'metadata' => 'override.json',
            'template' => 'local.blade.php', 'previousBase' => 'base.blade.php', 'currentBase' => 'base.blade.php'];
        $report = $this->tool->report($this->description(), ['documents' => [], 'copies' => [$copy]], 's1', 'limit', $this->temp);
        self::assertSame('view_contract_mismatch', $report['copies'][0]['compatibility']['status']);
        symlink($this->root.'/'.$source, $this->temp.'/outside.blade.php');
        $copy['currentBase'] = 'outside.blade.php';
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Missing or escaping source');
        $this->tool->report($this->description(), ['documents' => [], 'copies' => [$copy]], 's1', 'limit', $this->temp);
    }
}
