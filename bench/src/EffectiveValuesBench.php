<?php

declare(strict_types=1);

namespace Flex\Bench;

use Flex\Content\Editing\ResolveField;
use Flex\Publication\Internal\EffectiveValuesResolver;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Data\ReleaseAssets;
use PhpBench\Attributes\AfterMethods;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use UnexpectedValueException;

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

    /** @var array<string, array{values: array<string, mixed>, ancestors: list<string>}> */
    private array $resolvedSections = [];

    /** @var array<string, array<string, mixed>> */
    private array $resolvedDefaults = [];

    /** @var array<string, mixed> */
    private array $resolvedField = [];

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
    #[AfterMethods('checkSections')]
    public function benchResolveSectionsChain(): void
    {
        $this->resolvedSections = EffectiveValuesResolver::resolveSectionsForLocale($this->sections);
    }

    public function checkSections(): void
    {
        $last = $this->resolvedSections['sec-20'] ?? null;
        if (count($this->resolvedSections) !== 21 || $last === null
            || $last['ancestors'] !== ['sec-20', 'sec-16', 'sec-12', 'sec-08', 'sec-04', 'sec-base']
            || $last['values'] !== ['collection' => 'city', 'heading' => 'Base', 'limit' => 9, 'subtitle' => 'Subtitle 20', 'tone' => 'neutral']) {
            throw new UnexpectedValueException('Expected the full preset chain with inherited and overridden values.');
        }
    }

    #[Revs(200)]
    #[Iterations(5)]
    #[AfterMethods('checkDefaults')]
    public function benchResolveThemeDefaults(): void
    {
        $this->resolvedDefaults = EffectiveValuesResolver::resolveThemeDefaults(
            $this->registry(),
            'agency',
            ['studio.pickup-points' => ['afterId' => null]],
        );
    }

    public function checkDefaults(): void
    {
        if ($this->resolvedDefaults !== [
            'core.text-media' => ['heading' => 'Default Heading'],
            'studio.pickup-points' => ['afterId' => null, 'collection' => 'city', 'limit' => 6],
        ]) {
            throw new UnexpectedValueException('Expected merged parent, child and explicit defaults.');
        }
    }

    #[Revs(500)]
    #[Iterations(5)]
    #[AfterMethods('checkField')]
    public function benchResolveFieldValue(): void
    {
        $this->resolvedField = (new EffectiveValuesResolver)->resolveField(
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

    public function checkField(): void
    {
        if ($this->resolvedField !== ['present' => true, 'value' => 6, 'source' => 'shared', 'locked' => false]) {
            throw new UnexpectedValueException('Expected the unlocked shared value to override both defaults.');
        }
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
