<?php

declare(strict_types=1);

namespace FlexCMS\Bench;

use FlexCMS\Content\Editing\ResolveField;
use FlexCMS\Publication\Internal\EffectiveValuesResolver;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\ReleaseAssets;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;

#[BeforeMethods('setUp')]
final class EffectiveValuesBench
{
    private ?BlockRegistry $registry = null;

    private ?ResolveField $resolveField = null;

    /** @var array<string, array<string, mixed>> */
    private array $sections = [];

    /** @var array<string, mixed> */
    private array $localOverrides = [];

    /** @var array<string, mixed> */
    private array $sharedValues = [];

    /** @var array<string, mixed> */
    private array $lockedValues = [];

    /** @var array<string, mixed> */
    private array $themeDefaults = [];

    public function setUp(): void
    {
        $this->resolveField = new ResolveField;

        $this->registry = new BlockRegistry(
            releaseId: 'bench-r1',
            baseRelease: 'b1',
            profile: 'studio',
            blocks: [],
            themes: [
                'showcase' => [
                    'key' => 'showcase',
                    'parent' => null,
                    'defaults' => [
                        'studio.pickup-points' => ['limit' => 4, 'collection' => 'city'],
                        'core.text-media' => ['heading' => 'Default Heading'],
                    ],
                    'tokens' => ['--site-ink' => '#111111', '--site-accent' => '#3642aa', '--site-paper' => '#ffffff'],
                ],
                'agency' => [
                    'key' => 'agency',
                    'parent' => 'showcase',
                    'defaults' => [
                        'studio.pickup-points' => ['limit' => 6],
                    ],
                    'tokens' => ['--site-ink' => '#111111', '--site-accent' => '#195354', '--site-paper' => '#ffffff'],
                ],
            ],
            projects: [],
            assets: new ReleaseAssets('bench-r1', 'b1', 'studio', [], [], [], 'bench-r1/manifest.json', '', []),
            compiledViews: [],
            compatibility: [],
            rootMap: [],
            bladeCacheDir: '',
            checksum: str_repeat('0', 64),
        );

        $this->sections = [
            'sec-base' => ['limit' => 2, 'collection' => 'city', 'heading' => 'Base', 'tone' => 'neutral'],
        ];
        for ($i = 1; $i <= 20; $i++) {
            $parent = $i <= 4 ? 'sec-base' : sprintf('sec-%02d', $i - 4);
            $this->sections[sprintf('sec-%02d', $i)] = [
                'preset' => $parent,
                'limit' => ($i % 12) + 1,
                'subtitle' => "Subtitle {$i}",
            ];
        }

        $this->localOverrides = ['subtitle' => 'Local Subtitle'];
        $this->sharedValues = ['limit' => 6, 'collection' => 'city'];
        $this->lockedValues = [];
        $this->themeDefaults = ['limit' => 4, 'collection' => 'city'];
    }

    #[Revs(100)]
    #[Iterations(5)]
    public function benchResolveSectionsChain(): void
    {
        EffectiveValuesResolver::resolveSectionsForLocale($this->sections);
    }

    #[Revs(200)]
    #[Iterations(5)]
    public function benchResolveThemeDefaults(): void
    {
        EffectiveValuesResolver::resolveThemeDefaults(
            $this->registry(),
            'agency',
            ['studio.pickup-points' => ['afterId' => null]],
        );
    }

    #[Revs(500)]
    #[Iterations(5)]
    public function benchResolveFieldValue(): void
    {
        EffectiveValuesResolver::resolveFieldValue(
            $this->resolveField(),
            'studio.pickup-points',
            'limit',
            $this->localOverrides,
            $this->sharedValues,
            $this->lockedValues,
            $this->themeDefaults,
            static fn (mixed $v): bool => is_int($v) && $v >= 1 && $v <= 12,
            ['limit' => 2],
        );
    }

    private function registry(): BlockRegistry
    {
        return $this->registry ?? throw new \LogicException('Benchmark not initialized.');
    }

    private function resolveField(): ResolveField
    {
        return $this->resolveField ?? throw new \LogicException('Benchmark not initialized.');
    }
}
