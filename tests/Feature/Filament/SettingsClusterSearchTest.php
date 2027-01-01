<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use DomainException;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Flex\AdminKit\Components\JsonSchemaSettingsForm;
use Flex\Panels\Data\PanelContribution;
use Flex\Panels\Data\SettingsContribution;
use Flex\Panels\Pages\SettingsOverviewPage;
use Flex\Panels\Registries\PanelContributionRegistry;
use Flex\Panels\Registries\SettingsFormRegistry;
use Flex\Sdk\Settings\SettingsDtoContract;
use Flex\Seo\Admin\SeoPanelContribution;
use Flex\Site\Filament\SitePanelContribution;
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

            $cookie = $registry->searchSettings('STAFF_SESSION_COOKIE');
            self::assertCount(1, $cookie);
            self::assertSame('security.session_cookie', $cookie[0]->key);
            self::assertTrue($cookie[0]->isReadOnly());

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

    public function test_module_declaring_two_settings_dtos_renders_both_sections_and_is_idempotent_on_replay(): void
    {
        $settings = new SettingsFormRegistry;
        $contribution = new PanelContribution(
            moduleId: 'acme/multi',
            panels: ['admin'],
            settingsDtoClasses: [
                MultiApiSettingsDto::class,
                MultiBehaviorSettingsDto::class,
            ],
        );

        (new PanelContributionRegistry(settingsSchemas: $settings))->register($contribution);
        // Simulate Octane replay.
        (new PanelContributionRegistry(settingsSchemas: $settings))->register($contribution);

        self::assertCount(2, $settings->dtoClassesFor('acme/multi'));

        $sections = JsonSchemaSettingsForm::buildSectionsForModule('acme/multi', $settings);
        self::assertCount(2, $sections);
        self::assertSame('API Credentials', $sections[0]->getHeading());
        self::assertSame('Behavior', $sections[1]->getHeading());

        $firstChildren = $sections[0]->getDefaultChildComponents();
        self::assertIsArray($firstChildren);
        self::assertCount(1, $firstChildren);
        self::assertInstanceOf(TextInput::class, $firstChildren[0]);
        self::assertTrue($firstChildren[0]->isPassword());

        $secondChildren = $sections[1]->getDefaultChildComponents();
        self::assertIsArray($secondChildren);
        self::assertCount(1, $secondChildren);
        self::assertInstanceOf(Toggle::class, $secondChildren[0]);
    }
}

final readonly class MultiApiSettingsDto implements SettingsDtoContract
{
    public function __construct(public ?string $apiToken = null) {}

    public static function schema(): array
    {
        return [
            'title' => 'API Credentials',
            'type' => 'object',
            'properties' => [
                'apiToken' => [
                    'type' => ['string', 'null'],
                    'title' => 'API Token',
                    'x-flex-secret' => true,
                    'x-flex-levels' => ['global', 'site'],
                ],
            ],
        ];
    }

    public static function fromArray(array $data): static
    {
        return new self(apiToken: is_string($data['apiToken'] ?? null) ? $data['apiToken'] : null);
    }

    public function toArray(): array
    {
        return ['apiToken' => $this->apiToken];
    }
}

final readonly class MultiBehaviorSettingsDto implements SettingsDtoContract
{
    public function __construct(public bool $enabled = true) {}

    public static function schema(): array
    {
        return [
            'title' => 'Behavior',
            'type' => 'object',
            'properties' => [
                'enabled' => [
                    'type' => 'boolean',
                    'title' => 'Enabled',
                    'default' => true,
                    'x-flex-public-safe' => true,
                    'x-flex-levels' => ['global', 'site'],
                ],
            ],
        ];
    }

    public static function fromArray(array $data): static
    {
        return new self(enabled: (bool) ($data['enabled'] ?? true));
    }

    public function toArray(): array
    {
        return ['enabled' => $this->enabled];
    }
}
