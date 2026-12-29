<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use CoreX\Panels\Data\PanelContribution;
use CoreX\Panels\Registry\PanelContributionRegistry;
use FlexCMS\Chat\Filament\ChatPanelContribution;
use FlexCMS\Content\Filament\ContentPanelContribution;
use FlexCMS\Extensions\Filament\ExtensionsPanelContribution;
use FlexCMS\Forms\Filament\FormsPanelContribution;
use FlexCMS\Media\Filament\MediaPanelContribution;
use FlexCMS\Publication\Filament\PublicationPanelContribution;
use FlexCMS\Site\Filament\SitePanelContribution;
use FlexCMS\System\Filament\SystemPanelContribution;
use FlexStore\Storefront\Filament\StorefrontPanelContribution;
use PHPUnit\Framework\TestCase;

final class AdminPanelProgressiveDisclosureTest extends TestCase
{
    public function test_minimal_single_site_cms_shows_exactly_seven_menu_items_and_hides_switchers(): void
    {
        $registry = $this->makeRegistry();

        self::assertFalse($registry->shouldShowSiteSwitcher());
        self::assertFalse($registry->shouldShowLocaleSwitcher());

        $menu = $registry->navigationMenu();
        self::assertCount(7, $menu);
        self::assertSame(
            ['dashboard', 'pages', 'menus', 'media', 'publication', 'access', 'settings'],
            array_column($menu, 'id'),
        );

        $activeModules = array_map(static fn (PanelContribution $c): string => $c->moduleId, $registry->activeContributions());
        self::assertNotContains('flexcms/forms', $activeModules);
        self::assertNotContains('flexstore/storefront', $activeModules);
        self::assertNotContains('flexcms/chat', $activeModules);
    }

    public function test_enabling_sites_locales_and_optional_modules_reveals_switchers_and_groups(): void
    {
        $registry = $this->makeRegistry()
            ->setActiveSitesCount(2)
            ->setActiveLocalesCount(2)
            ->enableFeature('forms')
            ->enableFeature('store')
            ->enableFeature('chat');

        self::assertTrue($registry->shouldShowSiteSwitcher());
        self::assertTrue($registry->shouldShowLocaleSwitcher());

        $ids = array_column($registry->navigationMenu(), 'id');
        self::assertContains('catalog', $ids);
        self::assertContains('orders', $ids);
        self::assertContains('forms', $ids);
        self::assertContains('chat', $ids);
        self::assertCount(11, $ids);
    }

    private function makeRegistry(): PanelContributionRegistry
    {
        return (new PanelContributionRegistry)
            ->register(SitePanelContribution::contribution())
            ->register(ContentPanelContribution::contribution())
            ->register(PublicationPanelContribution::contribution())
            ->register(MediaPanelContribution::contribution())
            ->register(ExtensionsPanelContribution::contribution())
            ->register(SystemPanelContribution::contribution())
            ->register(FormsPanelContribution::contribution())
            ->register(StorefrontPanelContribution::contribution())
            ->register(ChatPanelContribution::contribution());
    }
}
