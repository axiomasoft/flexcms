<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use Flex\Chat\Filament\ChatPanelContribution;
use Flex\Content\Filament\ContentPanelContribution;
use Flex\Extensions\Filament\ExtensionsPanelContribution;
use Flex\Forms\Filament\FormsPanelContribution;
use Flex\Media\Filament\MediaPanelContribution;
use Flex\Panels\Data\PanelContribution;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Publication\Filament\PublicationPanelContribution;
use Flex\Site\Filament\SitePanelContribution;
use Flex\System\Filament\SystemPanelContribution;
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
        self::assertNotContains('flexcms/chat', $activeModules);
    }

    public function test_enabling_sites_locales_and_optional_modules_reveals_switchers_and_groups(): void
    {
        $registry = $this->makeRegistry()
            ->setActiveSitesCount(2)
            ->setActiveLocalesCount(2)
            ->installFeature('forms')
            ->installFeature('chat');

        self::assertTrue($registry->shouldShowSiteSwitcher());
        self::assertTrue($registry->shouldShowLocaleSwitcher());

        $ids = array_column($registry->navigationMenu(), 'id');
        self::assertContains('forms', $ids);
        self::assertContains('chat', $ids);
        self::assertCount(9, $ids);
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
            ->register(ChatPanelContribution::contribution());
    }
}
