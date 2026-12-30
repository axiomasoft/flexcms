<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use DomainException;
use FlexCMS\Panels\Data\SettingsContribution;
use FlexCMS\Panels\Pages\SettingsOverviewPage;
use FlexCMS\Panels\Registry\PanelContributionRegistry;
use FlexCMS\Seo\Admin\SeoPanelContribution;
use FlexCMS\Site\Filament\SitePanelContribution;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;

final class SettingsClusterSearchTest extends TestCase
{
    public function test_search_finds_env_locked_keys_and_blocks_editing_from_ui(): void
    {
        $container = new Container;
        Container::setInstance($container);

        $registry = (new PanelContributionRegistry)
            ->register(SitePanelContribution::contribution())
            ->register(SeoPanelContribution::contribution());
        $container->instance(PanelContributionRegistry::class, $registry);

        try {
            // seo.robots_indexing moved out of SitePanelContribution into SeoPanelContribution (P07).
            $siteKeys = array_map(
                static fn (SettingsContribution $s): string => $s->key,
                SitePanelContribution::contribution()->settings,
            );
            self::assertNotContains('seo.robots_indexing', $siteKeys);

            // All 6 baseline categories represented without closed enum.
            foreach (['general', 'domains', 'localization', 'seo', 'mail', 'security'] as $category) {
                self::assertNotEmpty(
                    $registry->settingsByCategory($category),
                    "Expected at least one setting in category {$category}.",
                );
            }

            // Open custom category works without modifying core/panels.
            $registry->settingsSchemas()->registerContribution(new SettingsContribution(
                key: 'billing.currency',
                category: 'billing',
                label: 'Default Currency',
            ));
            self::assertCount(1, $registry->settingsSchemas()->contributionsByCategory('billing'));

            // Keyword search finds .env-locked APP_URL parameter.
            $matches = $registry->searchSettings('APP_URL');
            self::assertCount(1, $matches);
            self::assertTrue($matches[0]->envLocked);
            self::assertTrue($matches[0]->isReadOnly());

            $page = new SettingsOverviewPage;
            $page->searchQuery = 'MAIL_MAILER';
            $filtered = $page->filteredSettings();
            self::assertCount(1, $filtered);
            self::assertSame('mail.mailer', $filtered[0]->key);

            // Editing an .env-locked parameter MUST throw DomainException.
            try {
                $page->updateSetting('app.url', 'https://evil.example');
                self::fail('Expected DomainException when modifying .env-locked setting.');
            } catch (DomainException $e) {
                self::assertStringContainsString('read-only', $e->getMessage());
            }

            // Editable setting updates draft values cleanly.
            $page->updateSetting('site.title', 'My Brand');
            self::assertSame('My Brand', $page->draftValues['site.title'] ?? null);
        } finally {
            Container::setInstance(null);
        }
    }
}
