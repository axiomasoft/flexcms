<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Panels;

use Closure;
use Filament\Navigation\NavigationGroup;
use FlexCMS\Panels\Data\NavGroupContribution;
use FlexCMS\Panels\Data\NavItemContribution;
use FlexCMS\Panels\Data\NavTarget;
use FlexCMS\Panels\Registries\NavigationRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class NavigationRegistryTest extends TestCase
{
    public function test_topological_sort_handles_after_before_unknown_anchors_and_cycles(): void
    {
        $registry = NavigationRegistry::withCoreGroups()
            ->registerGroup(new NavGroupContribution(
                id: 'seo',
                labelKey: 'seo::nav.group',
                fallbackLabel: 'SEO',
                after: NavigationRegistry::GROUP_CONTENT,
            ))
            ->registerGroup(new NavGroupContribution(
                id: 'analytics',
                labelKey: 'analytics::nav.group',
                fallbackLabel: 'Analytics',
                after: 'nonexistent-anchor',
            ))
            ->registerGroup(new NavGroupContribution(
                id: 'overview',
                labelKey: 'overview::nav.group',
                fallbackLabel: 'Overview',
                before: NavigationRegistry::GROUP_CONTENT,
            ));

        $ids = array_map(static fn (NavGroupContribution $g): string => $g->id, $registry->groups());
        self::assertSame(['overview', 'content', 'seo', 'store', 'communications', 'access', 'system', 'analytics'], $ids);

        self::assertSame('access', NavigationRegistry::azGuardNavigationGroup());
        $filamentGroups = $registry->filamentNavigationGroups();
        self::assertArrayHasKey('access', $filamentGroups);
        self::assertInstanceOf(NavigationGroup::class, $filamentGroups['access']);
        self::assertSame('Access', $filamentGroups['access']->getLabel());

        $cyclic = (new NavigationRegistry)
            ->registerGroup(new NavGroupContribution(id: 'a', labelKey: 'a', after: 'b'))
            ->registerGroup(new NavGroupContribution(id: 'b', labelKey: 'b', after: 'a'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cycle detected');
        $cyclic->groups();
    }

    public function test_lazy_nav_target_page_never_calls_get_route_name_during_registration_or_compilation(): void
    {
        RouteThrowingPage::$calls = 0;

        $registry = NavigationRegistry::withCoreGroups()
            ->registerItem(new NavItemContribution(
                id: 'seo.overview',
                groupId: 'seo',
                labelKey: 'seo::nav.overview',
                target: NavTarget::page(RouteThrowingPage::class),
                fallbackLabel: 'SEO Overview',
                requiredPermission: 'seo.settings.manage',
            ));

        $items = $registry->items('seo');
        self::assertCount(1, $items);

        $compiled = $registry->compile();
        self::assertSame(0, RouteThrowingPage::calls());
        self::assertSame(0, self::countClosures($compiled));
        self::assertSame('page', $compiled['items'][0]['target']['kind']);
        self::assertSame(RouteThrowingPage::class, $compiled['items'][0]['target']['target']);
    }

    public function test_nav_item_filtering_by_feature_and_permission(): void
    {
        $registry = NavigationRegistry::withCoreGroups()
            ->registerItem(new NavItemContribution(
                id: 'a',
                groupId: 'content',
                labelKey: 'a',
                target: NavTarget::url('/a'),
                requiredPermission: 'a.view',
                sort: 20,
            ))
            ->registerItem(new NavItemContribution(
                id: 'b',
                groupId: 'content',
                labelKey: 'b',
                target: NavTarget::url('/b'),
                requiredFeature: 'seo',
                sort: 10,
            ));

        $hidden = $registry->items(
            groupId: 'content',
            featureChecker: static fn (string $f): bool => false,
            permissionChecker: static fn (string $p): bool => true,
        );
        self::assertSame(['a'], array_column($hidden, 'id'));

        $visible = $registry->items(
            groupId: 'content',
            featureChecker: static fn (string $f): bool => $f === 'seo',
            permissionChecker: static fn (string $p): bool => $p === 'a.view',
        );
        self::assertSame(['b', 'a'], array_column($visible, 'id'));
    }

    private static function countClosures(mixed $value): int
    {
        if ($value instanceof Closure) {
            return 1;
        }
        if (! is_array($value)) {
            return 0;
        }
        $count = 0;
        foreach ($value as $item) {
            $count += self::countClosures($item);
        }

        return $count;
    }
}

final class RouteThrowingPage
{
    public static int $calls = 0;

    public static function calls(): int
    {
        return self::$calls;
    }

    public static function getRouteName(): string
    {
        self::$calls++;
        throw new RuntimeException('getRouteName() must NEVER be called during registration or compilation.');
    }

    /** @param array<mixed> $parameters */
    public static function getUrl(array $parameters = [], ?string $panel = null): string
    {
        self::$calls++;
        throw new RuntimeException('getUrl() must NEVER be called during registration or compilation.');
    }
}
