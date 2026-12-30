<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Registry;

use Filament\Panel;
use Filament\Widgets\Widget;
use FlexCMS\Foundation\Modules\Data\CompiledModules;
use FlexCMS\Panels\Contracts\ContributesToPanel;
use FlexCMS\Panels\Data\PanelContribution;
use FlexCMS\Panels\Data\SavedViewPreset;
use FlexCMS\Panels\Data\SettingsContribution;
use FlexCMS\Panels\Data\SlotContribution;
use FlexCMS\Panels\Enums\AdminNavGroup;
use FlexCMS\Panels\Enums\SettingsCategory;
use Packman\Extensions\Contracts\Composition\WithPanels;

final class PanelContributionRegistry
{
    /** @var array<string, PanelContribution> */
    private array $contributions = [];

    private int $activeSitesCount = 1;

    private int $activeLocalesCount = 1;

    /** @var list<string> */
    private array $enabledFeatures = [];

    public function register(PanelContribution $contribution): self
    {
        $this->contributions[$contribution->moduleId] = $contribution;

        return $this;
    }

    public function has(string $moduleId): bool
    {
        return isset($this->contributions[$moduleId]);
    }

    /** @return list<string> */
    public function moduleIds(): array
    {
        return array_keys($this->contributions);
    }

    public function loadFromCompiledModules(CompiledModules $compiled): self
    {
        foreach ($compiled->modules as $descriptor) {
            if (! in_array(WithPanels::class, $descriptor->facets, true)) {
                continue;
            }
            $moduleClass = $descriptor->class;
            if (! class_exists($moduleClass) || ! is_a($moduleClass, WithPanels::class, true)) {
                continue;
            }
            $module = new $moduleClass;
            foreach ($module->panelProviders() as $providerClass) {
                if (is_a($providerClass, ContributesToPanel::class, true)) {
                    $this->register($providerClass::contribution());
                }
            }
        }

        return $this;
    }

    public function setActiveSitesCount(int $count): self
    {
        $this->activeSitesCount = max(1, $count);

        return $this;
    }

    public function getActiveSitesCount(): int
    {
        return $this->activeSitesCount;
    }

    public function setActiveLocalesCount(int $count): self
    {
        $this->activeLocalesCount = max(1, $count);

        return $this;
    }

    public function getActiveLocalesCount(): int
    {
        return $this->activeLocalesCount;
    }

    /** @param list<string> $features */
    public function setEnabledFeatures(array $features): self
    {
        $this->enabledFeatures = array_values(array_unique($features));

        return $this;
    }

    public function enableFeature(string $feature): self
    {
        if (! in_array($feature, $this->enabledFeatures, true)) {
            $this->enabledFeatures[] = $feature;
        }

        return $this;
    }

    /** @return list<string> */
    public function enabledFeatures(): array
    {
        return $this->enabledFeatures;
    }

    public function hasFeature(string $feature): bool
    {
        return in_array($feature, $this->enabledFeatures, true);
    }

    public function shouldShowSiteSwitcher(): bool
    {
        return $this->activeSitesCount > 1;
    }

    public function shouldShowLocaleSwitcher(): bool
    {
        return $this->activeLocalesCount > 1;
    }

    /** @return list<PanelContribution> */
    public function activeContributions(): array
    {
        $active = [];
        foreach ($this->contributions as $contribution) {
            if ($contribution->requiredFeature !== null && ! $this->hasFeature($contribution->requiredFeature)) {
                continue;
            }
            $active[] = $contribution;
        }

        return $active;
    }

    /** @return list<SettingsContribution> */
    public function allSettings(): array
    {
        $settings = [];
        foreach ($this->activeContributions() as $contribution) {
            foreach ($contribution->settings as $setting) {
                $settings[] = $setting;
            }
        }

        return $settings;
    }

    /** @return list<SettingsContribution> */
    public function settingsByCategory(SettingsCategory $category): array
    {
        return array_values(array_filter(
            $this->allSettings(),
            static fn (SettingsContribution $setting): bool => $setting->category === $category,
        ));
    }

    /** @return list<SettingsContribution> */
    public function searchSettings(string $query): array
    {
        return array_values(array_filter(
            $this->allSettings(),
            static fn (SettingsContribution $setting): bool => $setting->matchesQuery($query),
        ));
    }

    public function findSetting(string $key): ?SettingsContribution
    {
        foreach ($this->allSettings() as $setting) {
            if ($setting->key === $key) {
                return $setting;
            }
        }

        return null;
    }

    /** @return list<SlotContribution> */
    public function slotsFor(string $slotName): array
    {
        $slots = [];
        foreach ($this->activeContributions() as $contribution) {
            foreach ($contribution->slots as $slot) {
                if ($slot->slot === $slotName) {
                    $slots[] = $slot;
                }
            }
        }
        usort($slots, static fn (SlotContribution $a, SlotContribution $b): int => $b->priority <=> $a->priority);

        return $slots;
    }

    /** @return list<SavedViewPreset> */
    public function savedViewsFor(string $resource): array
    {
        $views = [];
        foreach ($this->activeContributions() as $contribution) {
            foreach ($contribution->savedViews as $preset) {
                if ($preset->resource === $resource) {
                    $views[] = $preset;
                }
            }
        }

        return $views;
    }

    /**
     * Progressive disclosure navigation summary.
     * Minimal 1-site CMS (no forms/store/chat) exposes exactly 7 items.
     *
     * @return list<array{id: string, label: string, group: ?AdminNavGroup}>
     */
    public function navigationMenu(): array
    {
        $items = [
            ['id' => 'dashboard', 'label' => 'Dashboard', 'group' => null],
            ['id' => 'pages', 'label' => 'Pages', 'group' => AdminNavGroup::Content],
            ['id' => 'menus', 'label' => 'Menus & Sections', 'group' => AdminNavGroup::Content],
            ['id' => 'media', 'label' => 'Media Library', 'group' => AdminNavGroup::Content],
            ['id' => 'publication', 'label' => 'Publication', 'group' => AdminNavGroup::Content],
        ];

        if ($this->hasFeature('store')) {
            $items[] = ['id' => 'catalog', 'label' => 'Catalog', 'group' => AdminNavGroup::Store];
            $items[] = ['id' => 'orders', 'label' => 'Orders', 'group' => AdminNavGroup::Store];
        }

        if ($this->hasFeature('forms')) {
            $items[] = ['id' => 'forms', 'label' => 'Forms', 'group' => AdminNavGroup::Communications];
        }

        if ($this->hasFeature('chat')) {
            $items[] = ['id' => 'chat', 'label' => 'Chats', 'group' => AdminNavGroup::Communications];
        }

        $items[] = ['id' => 'access', 'label' => 'Team & Access', 'group' => AdminNavGroup::Access];
        $items[] = ['id' => 'settings', 'label' => 'Settings', 'group' => AdminNavGroup::System];

        return $items;
    }

    public function applyToPanel(Panel $panel): void
    {
        $resources = [];
        $pages = [];
        $widgets = [];
        $clusters = [];

        foreach ($this->activeContributions() as $contribution) {
            array_push($resources, ...$contribution->resources);
            array_push($pages, ...$contribution->pages);
            array_push($widgets, ...$contribution->widgets);
            array_push($clusters, ...$contribution->clusters);
        }

        if ($resources !== []) {
            $panel->resources(array_values(array_unique($resources)));
        }
        if ($pages !== []) {
            $panel->pages(array_values(array_unique($pages)));
        }
        $validWidgets = [];
        foreach (array_unique($widgets) as $widgetClass) {
            if (is_subclass_of($widgetClass, Widget::class)) {
                $validWidgets[] = $widgetClass;
            }
        }
        if ($validWidgets !== []) {
            $panel->widgets($validWidgets);
        }

        $clusterDirs = [];
        foreach (array_unique($clusters) as $clusterClass) {
            if (! class_exists($clusterClass)) {
                continue;
            }
            $ref = new \ReflectionClass($clusterClass);
            $file = $ref->getFileName();
            if ($file === false) {
                continue;
            }
            $dir = dirname($file);
            $namespace = $ref->getNamespaceName();
            $clusterDirs[$dir] = $namespace;
        }
        foreach ($clusterDirs as $dir => $namespace) {
            $panel->discoverClusters(in: $dir, for: $namespace);
        }
    }
}
