<?php

declare(strict_types=1);

namespace Flex\Panels\Pages;

use AzGuard\Filament\Concerns\AuthorizesPage;
use BackedEnum;
use DomainException;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Settings\CascadeSettingsStore;
use Flex\Panels\Clusters\SettingsCluster;
use Flex\Panels\Data\SettingsContribution;
use Flex\Panels\Registries\PanelContributionRegistry;

final class SettingsOverviewPage extends Page
{
    use AuthorizesPage;

    #[\Override]
    protected static ?string $cluster = SettingsCluster::class;

    #[\Override]
    protected static ?string $slug = 'overview';

    protected static ?string $azguardKey = 'settings.overview';

    protected static bool $isLazy = false;

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    #[\Override]
    protected static ?int $navigationSort = 1;

    #[\Override]
    protected string $view = 'flex-panels::pages.settings-overview';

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
                fn (SettingsContribution $item): bool => $item->category === $this->selectedCategory,
            ));
        }

        return $settings;
    }

    /** @return list<array{id: string, label: string}> */
    public function categories(): array
    {
        $seen = [];
        $categories = [];
        foreach (app(PanelContributionRegistry::class)->allSettings() as $setting) {
            if (isset($seen[$setting->category])) {
                continue;
            }
            $seen[$setting->category] = true;
            $categories[] = [
                'id' => $setting->category,
                'label' => $setting->categoryLabel(),
            ];
        }

        return $categories;
    }

    public function persistedValue(string $key): mixed
    {
        if (array_key_exists($key, $this->draftValues)) {
            return $this->draftValues[$key];
        }

        if (app()->bound(CascadeSettingsStore::class)) {
            [$namespace, $settingKey] = self::splitKey($key);
            $ctx = app()->bound(ExecutionContext::class) ? app(ExecutionContext::class) : null;

            return app(CascadeSettingsStore::class)->get(
                namespace: $namespace,
                settingKey: $settingKey,
                tenantId: $ctx instanceof ExecutionContext ? $ctx->tenantId : null,
                scopeId: $ctx instanceof ExecutionContext ? $ctx->scope->scopeId : null,
            );
        }

        return null;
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

        if (app()->bound(CascadeSettingsStore::class)) {
            [$namespace, $settingKey] = self::splitKey($key);
            $ctx = app()->bound(ExecutionContext::class) ? app(ExecutionContext::class) : null;
            if ($ctx instanceof ExecutionContext) {
                app(CascadeSettingsStore::class)->put(
                    scopeType: 'site',
                    tenantId: $ctx->tenantId,
                    scopeId: $ctx->scope->scopeId,
                    namespace: $namespace,
                    settingKey: $settingKey,
                    value: $value,
                );
            } else {
                app(CascadeSettingsStore::class)->put(
                    scopeType: 'global',
                    tenantId: null,
                    scopeId: null,
                    namespace: $namespace,
                    settingKey: $settingKey,
                    value: $value,
                );
            }
        }
    }

    /** @return array{0: string, 1: string} */
    private static function splitKey(string $key): array
    {
        if (str_contains($key, '.')) {
            [$namespace, $rest] = explode('.', $key, 2);

            return [$namespace !== '' ? $namespace : 'general', $rest !== '' ? $rest : $key];
        }

        return ['general', $key];
    }
}
