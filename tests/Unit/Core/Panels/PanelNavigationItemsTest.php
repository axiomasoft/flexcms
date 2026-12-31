<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Panels;

use Filament\FilamentManager;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Flex\Panels\Data\NavItemContribution;
use Flex\Panels\Data\NavTarget;
use Flex\Panels\Data\PanelContribution;
use Flex\Panels\Registries\PanelContributionRegistry;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

/** Declared `NavItemContribution`s must reach the Filament sidebar, gated per request rather than at boot. */
final class PanelNavigationItemsTest extends TestCase
{
    private ?Container $previousContainer = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
    }

    protected function tearDown(): void
    {
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public function test_declared_items_reach_the_panel_and_follow_features_permissions_and_access(): void
    {
        $app = new Application(dirname(__DIR__, 4));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $panel = Panel::make()->id('admin')->path('admin')->authGuard('staff');
        $filament = new FilamentManager;
        $filament->setCurrentPanel($panel);
        $app->instance('filament', $filament);

        $registry = new PanelContributionRegistry;
        $app->instance(PanelContributionRegistry::class, $registry);
        $registry->register(new PanelContribution(
            moduleId: 'acme/reviews',
            requiredFeature: 'reviews',
            navItems: [
                self::item('reviews.list', sort: 50),
                self::item('reviews.reports', sort: 10, after: 'reviews.list', permission: 'reviews.report'),
                self::item('reviews.locked', target: NavTarget::page(InaccessibleNavPage::class)),
            ],
        ));
        $registry->register(new PanelContribution(
            moduleId: 'acme/partners',
            panels: ['partners'],
            navItems: [self::item('partners.home')],
        ));

        $registry->applyToPanel($panel);
        /** @var array<string, NavigationItem> $items */
        $items = [];
        foreach ($panel->getNavigationItems() as $item) {
            $items[(string) $item->getUrl()] = $item;
        }

        self::assertSame(['/reviews.list', '/reviews.reports', '/reviews.locked'], array_keys($items));
        self::assertSame('reviews.list', $items['/reviews.list']->getLabel());
        self::assertSame('content', $items['/reviews.list']->getGroup());
        self::assertSame(50, $items['/reviews.reports']->getSort(), 'An item never sorts ahead of its anchor.');

        self::assertFalse($items['/reviews.list']->isVisible(), 'The owning module is disabled.');
        $registry->installFeature('reviews');
        self::assertTrue($items['/reviews.list']->isVisible());
        self::assertFalse($items['/reviews.locked']->isVisible());

        self::assertFalse($items['/reviews.reports']->isVisible(), 'Nobody is signed in.');
        $app->instance('auth', self::authWith(['other.permission']));
        self::assertFalse($items['/reviews.reports']->isVisible());
        $app->instance('auth', self::authWith(['reviews.report']));
        self::assertTrue($items['/reviews.reports']->isVisible());
    }

    private static function item(
        string $id,
        int $sort = 100,
        ?string $after = null,
        ?string $permission = null,
        ?NavTarget $target = null,
    ): NavItemContribution {
        return new NavItemContribution(
            id: $id,
            groupId: 'content',
            labelKey: $id,
            target: $target ?? NavTarget::url('/'.$id),
            fallbackLabel: $id,
            requiredPermission: $permission,
            after: $after,
            sort: $sort,
        );
    }

    /** @param list<string> $permissions */
    private static function authWith(array $permissions): AuthFactory
    {
        $user = self::createStub(AuthorizableNavUser::class);
        $user->method('can')->willReturnCallback(
            static fn (mixed $ability): bool => in_array($ability, $permissions, true),
        );
        $guard = self::createStub(Guard::class);
        $guard->method('user')->willReturn($user);
        $auth = self::createStub(AuthFactory::class);
        $auth->method('guard')->willReturn($guard);

        return $auth;
    }
}

interface AuthorizableNavUser extends Authenticatable, Authorizable {}

final class InaccessibleNavPage
{
    /** @param array<string, mixed> $parameters */
    public static function getUrl(?string $name = null, array $parameters = [], ?string $panel = null): string
    {
        return '/reviews.locked';
    }

    public static function canAccess(): bool
    {
        return false;
    }
}
