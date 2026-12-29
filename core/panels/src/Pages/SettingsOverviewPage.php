<?php

declare(strict_types=1);

namespace CoreX\Panels\Pages;

use AzGuard\Filament\Concerns\AuthorizesPage;
use BackedEnum;
use CoreX\Panels\Clusters\SettingsCluster;
use CoreX\Panels\Data\SettingsContribution;
use CoreX\Panels\Enums\SettingsCategory;
use CoreX\Panels\Registry\PanelContributionRegistry;
use DomainException;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

final class SettingsOverviewPage extends Page
{
    use AuthorizesPage;

    protected static ?string $cluster = SettingsCluster::class;

    protected static ?string $slug = 'overview';

    protected static ?string $azguardKey = 'settings.overview';

    protected static bool $isLazy = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static ?int $navigationSort = 1;

    protected string $view = 'corex-panels::pages.settings-overview';

    public string $searchQuery = '';

    public ?string $selectedCategory = null;

    /** @var array<string, mixed> */
    public array $draftValues = [];

    public static function getNavigationLabel(): string
    {
        return 'Overview';
    }

    public function getTitle(): string
    {
        return 'Settings';
    }

    /** @return list<SettingsContribution> */
    public function filteredSettings(): array
    {
        $registry = app(PanelContributionRegistry::class);
        $settings = $registry->searchSettings($this->searchQuery);

        if ($this->selectedCategory !== null && $this->selectedCategory !== '') {
            $settings = array_values(array_filter(
                $settings,
                fn (SettingsContribution $item): bool => $item->category->value === $this->selectedCategory,
            ));
        }

        return $settings;
    }

    /** @return list<SettingsCategory> */
    public function categories(): array
    {
        return SettingsCategory::cases();
    }

    public function updateSetting(string $key, mixed $value): void
    {
        $setting = app(PanelContributionRegistry::class)->findSetting($key);
        if (! $setting instanceof SettingsContribution) {
            throw new DomainException("Unknown setting key: {$key}");
        }
        if ($setting->isReadOnly()) {
            throw new DomainException("Setting '{$key}' is read-only and locked by environment configuration.");
        }

        $this->draftValues[$key] = $value;
    }
}
