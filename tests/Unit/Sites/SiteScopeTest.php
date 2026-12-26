<?php

declare(strict_types=1);

namespace Tests\Unit\Sites;

use CoreX\Context\Data\PhysicalBinding;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteKey;
use FlexCMS\Sites\SiteScope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

#[CoversClass(SiteScope::class)]
#[CoversClass(SiteKey::class)]
final class SiteScopeTest extends TestCase
{
    public function test_exposes_attributes_key_and_immutability(): void
    {
        $binding = new PhysicalBinding('dep-1', 'bind-1', 1, 'inc-1', str_repeat('a', 64));
        $scope = new SiteScope(
            installationId: 'inst-1',
            accountId: 'acc-1',
            workspaceId: null,
            siteId: 'site-a',
            locale: 'ru',
            physical: $binding,
            version: 3,
            channel: ['code' => 'web'],
            attributes: ['feature.x' => true, 'empty' => null],
        );

        self::assertTrue((new ReflectionClass(SiteScope::class))->isReadOnly());
        self::assertTrue($scope->attribute('feature.x'));
        self::assertSame('fallback', $scope->attribute('missing', 'fallback'));
        self::assertSame('default-for-null', $scope->attribute('empty', 'default-for-null'));

        $key = $scope->key();
        self::assertSame(['installation_id' => 'inst-1', 'site_id' => 'site-a'], $key->columns());
        $scope->assertSame(new SiteKey('inst-1', 'site-a'));
        self::addToAssertionCount(1);
    }

    public function test_assert_same_throws_denied_on_installation_or_site_mismatch(): void
    {
        $scope = new SiteScope(
            'inst-1',
            'acc-1',
            null,
            'site-a',
            'ru',
            new PhysicalBinding('dep-1', 'bind-1', 1, 'inc-1', str_repeat('a', 64)),
            1,
        );

        foreach ([
            new SiteKey('inst-2', 'site-a'),
            new SiteKey('inst-1', 'site-b'),
        ] as $other) {
            try {
                $scope->assertSame($other);
                self::fail('Expected Denied exception on mismatched SiteKey.');
            } catch (Denied $e) {
                self::assertSame('hidden', $e->getMessage());
                self::assertSame(404, $e->getCode());
            }
        }
    }
}
