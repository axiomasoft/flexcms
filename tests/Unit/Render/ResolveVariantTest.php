<?php

declare(strict_types=1);

namespace Tests\Unit\Render;

use DomainException;
use FlexCMS\Render\ResolveVariant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ResolveVariant::class)]
final class ResolveVariantTest extends TestCase
{
    public function test_follows_studio_theme_parent_package_priority_order(): void
    {
        $resolver = new ResolveVariant;
        $layers = [
            'studio' => ['hero' => ['viewContract' => 2, 'assetsReady' => true, 'path' => 'studio.hero']],
            'theme' => ['hero' => ['viewContract' => 2, 'assetsReady' => true, 'path' => 'theme.hero']],
            'parent' => ['hero' => ['viewContract' => 2, 'assetsReady' => true, 'path' => 'parent.hero']],
            'package' => ['hero' => ['viewContract' => 2, 'assetsReady' => true, 'path' => 'package.hero']],
        ];

        $res = $resolver->handle($layers, ['hero' => false], 2, 'hero');
        self::assertSame(['layer' => 'studio', 'variant' => 'hero', 'view' => 'studio.hero', 'fallback' => false], $res);

        unset($layers['studio']);
        self::assertSame('theme', $resolver->handle($layers, ['hero' => false], 2, 'hero')['layer']);

        unset($layers['theme']);
        self::assertSame('parent', $resolver->handle($layers, ['hero' => false], 2, 'hero')['layer']);

        unset($layers['parent']);
        self::assertSame('package', $resolver->handle($layers, ['hero' => false], 2, 'hero')['layer']);
    }

    public function test_exact_variant_in_package_beats_local_default_fallback(): void
    {
        $resolver = new ResolveVariant;
        $layers = [
            'studio' => ['default' => ['viewContract' => 1, 'assetsReady' => true, 'path' => 'studio.default']],
            'package' => ['compact' => ['viewContract' => 1, 'assetsReady' => true, 'path' => 'pkg.compact']],
        ];

        $res = $resolver->handle($layers, ['compact' => true, 'default' => false], 1, 'compact');
        self::assertSame('package', $res['layer']);
        self::assertSame('compact', $res['variant']);
        self::assertFalse($res['fallback']);
        self::assertSame('pkg.compact', $res['view']);
    }

    public function test_falls_back_to_default_only_when_allowed(): void
    {
        $resolver = new ResolveVariant;
        $layers = [
            'package' => ['default' => ['viewContract' => 1, 'assetsReady' => true, 'path' => 'pkg.default']],
        ];

        $fallback = $resolver->handle($layers, ['compact' => true, 'default' => false], 1, 'compact');
        self::assertTrue($fallback['fallback']);
        self::assertSame('default', $fallback['variant']);
        self::assertSame('pkg.default', $fallback['view']);

        $this->assertThrowsMessage(
            'variant_missing',
            static fn (): array => $resolver->handle($layers, ['compact' => false, 'default' => false], 1, 'compact'),
        );
    }

    public function test_defaults_null_requested_and_rejects_invalid_states(): void
    {
        $resolver = new ResolveVariant;

        self::assertSame(
            'pkg.default',
            $resolver->handle(
                ['package' => ['default' => ['viewContract' => 1, 'assetsReady' => true, 'path' => 'pkg.default']]],
                ['default' => false],
                1,
                null,
            )['view'],
        );

        $this->assertThrowsMessage(
            'unknown_variant',
            static fn (): array => $resolver->handle([], ['default' => false], 1, 'missing'),
        );

        $this->assertThrowsMessage(
            'view_contract_mismatch',
            static fn (): array => $resolver->handle(
                ['package' => ['default' => ['viewContract' => 9, 'assetsReady' => true, 'path' => 'p']]],
                ['default' => false],
                1,
                'default',
            ),
        );

        $this->assertThrowsMessage(
            'assets_unavailable',
            static fn (): array => $resolver->handle(
                ['package' => ['default' => ['viewContract' => 1, 'assetsReady' => false, 'path' => 'p']]],
                ['default' => false],
                1,
                'default',
            ),
        );
    }

    /** @param callable(): mixed $fn */
    private function assertThrowsMessage(string $expected, callable $fn): void
    {
        try {
            $fn();
            self::fail("Expected DomainException '{$expected}'.");
        } catch (DomainException $e) {
            self::assertSame($expected, $e->getMessage());
        }
    }
}
