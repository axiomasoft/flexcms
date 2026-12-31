<?php

declare(strict_types=1);

namespace Tests\Unit\Publication;

use Flex\Content\Editing\ResolveField;
use Flex\Publication\Internal\EffectiveValuesResolver;
use Flex\Render\Data\BlockRegistry;
use Flex\Render\Data\ReleaseAssets;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(EffectiveValuesResolver::class)]
final class EffectiveValuesResolverTest extends TestCase
{
    public function test_resolves_field_precedence_and_preserves_null_false_zero_and_empty_list(): void
    {
        $resolver = new ResolveField;

        $layers = [
            'locked' => ['title' => 'LOCKED'],
            'local' => ['title' => 'LOCAL', 'zero' => 0, 'flag' => false, 'nil' => null, 'empty' => []],
            'shared' => ['title' => 'SHARED', 'zero' => 9, 'flag' => true, 'nil' => 'fallback', 'empty' => ['x'], 'sub' => 'SHARED_SUB'],
            'theme' => ['title' => 'THEME', 'sub' => 'THEME_SUB', 'extra' => 'THEME_EXTRA'],
            'schema' => ['title' => 'SCHEMA', 'extra' => 'SCHEMA_EXTRA', 'onlySchema' => 'SCHEMA_ONLY'],
        ];

        $resolve = static function (string $field, array $l) use ($resolver): array {
            $effective = new EffectiveValuesResolver;

            /** @var array<string, array<string, mixed>> $l */
            return $effective->resolveField(
                resolveField: $resolver,
                blockType: 'test.block',
                field: $field,
                localOverrides: $l['local'] ?? [],
                sharedValues: $l['shared'] ?? [],
                lockedValues: $l['locked'] ?? [],
                themeDefaults: $l['theme'] ?? [],
                schemaDefaults: $l['schema'] ?? [],
            );
        };

        $locked = $resolve('title', $layers);
        self::assertSame(['present' => true, 'value' => 'LOCKED', 'source' => 'locked', 'locked' => true], $locked);

        self::assertSame(['present' => true, 'value' => 0, 'source' => 'local', 'locked' => false], $resolve('zero', $layers));
        self::assertSame(['present' => true, 'value' => false, 'source' => 'local', 'locked' => false], $resolve('flag', $layers));
        self::assertSame(['present' => true, 'value' => null, 'source' => 'local', 'locked' => false], $resolve('nil', $layers));
        self::assertSame(['present' => true, 'value' => [], 'source' => 'local', 'locked' => false], $resolve('empty', $layers));
        self::assertSame(['present' => true, 'value' => 'SHARED_SUB', 'source' => 'shared', 'locked' => false], $resolve('sub', $layers));
        self::assertSame(['present' => true, 'value' => 'THEME_EXTRA', 'source' => 'theme', 'locked' => false], $resolve('extra', $layers));
        self::assertSame(['present' => true, 'value' => 'SCHEMA_ONLY', 'source' => 'schema', 'locked' => false], $resolve('onlySchema', $layers));
        self::assertSame(['present' => false], $resolve('missing', $layers));
    }

    public function test_resolves_theme_inheritance_and_shared_section_preset_chains(): void
    {
        $registry = new BlockRegistry(
            releaseId: 'b1',
            baseRelease: 'b1',
            profile: 'cms',
            blocks: [],
            themes: [
                'parent' => ['key' => 'parent', 'defaults' => ['hero' => ['title' => 'Parent', 'limit' => 3]]],
                'child' => ['key' => 'child', 'parent' => 'parent', 'defaults' => ['hero' => ['limit' => 6]]],
            ],
            projects: [],
            assets: new ReleaseAssets('b1', 'b1', 'cms', [], [], [], 'manifest.json', '/tmp', []),
            compiledViews: [],
            compatibility: [],
            rootMap: [],
            bladeCacheDir: '/tmp',
            checksum: str_repeat('a', 64),
        );

        $defaults = EffectiveValuesResolver::resolveThemeDefaults($registry, 'child', [
            'hero' => ['limit' => 9],
        ]);
        self::assertSame(['hero' => ['limit' => 9, 'title' => 'Parent']], $defaults);

        $sections = EffectiveValuesResolver::resolveSectionsForLocale([
            'root' => ['a' => 1, 'b' => 2],
            'mid' => ['preset' => 'root', 'b' => 20, 'c' => 30],
            'leaf' => ['preset' => 'mid', 'c' => 300],
        ]);

        self::assertSame(['a' => 1, 'b' => 20, 'c' => 300], $sections['leaf']['values']);
        self::assertSame(['leaf', 'mid', 'root'], $sections['leaf']['ancestors']);
    }

    public function test_normalize_nested_map_sorts_keys_deterministically(): void
    {
        $normalized = EffectiveValuesResolver::normalizeNestedMap([
            'z' => ['b' => 2, 'a' => 1],
            'a' => ['y' => 9, 'x' => 8],
        ]);

        self::assertSame(['a' => ['x' => 8, 'y' => 9], 'z' => ['a' => 1, 'b' => 2]], $normalized);
    }
}
