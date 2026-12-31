<?php

declare(strict_types=1);

namespace Flex\Panels\Registries;

use Filament\Panel;
use Filament\Widgets\Widget;
use Flex\Foundation\Modules\Data\CompiledModules;
use Flex\Kernel\Runtime\Resettable;
use Flex\Panels\Contracts\ContributesToPanel;
use Flex\Panels\Data\AdminAssetDescriptor;
use Flex\Panels\Data\NavGroupContribution;
use Flex\Panels\Data\NavItemContribution;
use Flex\Panels\Data\PanelContribution;
use Flex\Panels\Data\SavedViewPreset;
use Flex\Panels\Data\SettingsContribution;
use Flex\Panels\Data\SlotContribution;
use Flex\Sdk\Placements\AppPlacementDescriptor;
use WeakMap;

/**
 * Coordinates panel contributions across modules and panels (ADR-007, K09):
 * - Merges multiple `ContributesToPanel` providers per module (never overwrites by `moduleId`).
 * - Filters `applyToPanel()` and queries by `$panel->getId()`.
 * - Registers installed surfaces unconditionally so `route:cache` never freezes feature flags;
 *   feature gating is enforced dynamically at runtime via `isSurfaceFeatureEnabled()`.
 * - Idempotently applies to each `Panel` instance at most once.
 */
final class PanelContributionRegistry implements Resettable
{
    /** @var array<string, list<PanelContribution>> */
    private array $contributions = [];

    /** @var array<string, true> */
    private array $registeredContributionKeys = [];

    /** @var WeakMap<Panel, true> */
    private WeakMap $appliedPanels;

    private readonly NavigationRegistry $navigation;

    private readonly SlotRegistry $slots;

    private readonly SettingsFormRegistry $settingsSchemas;

    private readonly AppPlacementRegistry $placements;

    private int $activeSitesCount = 1;

    private int $activeLocalesCount = 1;

    /** @var array<string, true> composition-time installed features; never cleared by reset() */
    private array $installedFeatures = [];

    /** @var array<string, true>|null per-request feature override; cleared to null by reset() */
    private ?array $featureOverrides = null;

    public function __construct(
        ?NavigationRegistry $navigation = null,
        ?SlotRegistry $slots = null,
        ?SettingsFormRegistry $settingsSchemas = null,
        ?AppPlacementRegistry $placements = null,
    ) {
        $this->appliedPanels = new WeakMap;
        $this->navigation = $navigation ?? NavigationRegistry::withCoreGroups();
        $this->slots = $slots ?? new SlotRegistry;
        $this->settingsSchemas = $settingsSchemas ?? new SettingsFormRegistry;
        $this->placements = $placements ?? new AppPlacementRegistry;
    }

    public function reset(): void
    {
        $this->activeSitesCount = 1;
        $this->activeLocalesCount = 1;
        $this->featureOverrides = null;
    }

    public function navigation(): NavigationRegistry
    {
        return $this->navigation;
    }

    public function navigationForPanel(string $panelId): NavigationRegistry
    {
        $scoped = NavigationRegistry::withCoreGroups();

        foreach ($this->navigation->groups($panelId) as $group) {
            $scoped->registerGroup($group);
        }

        foreach ($this->navigation->items(panelId: $panelId) as $item) {
            $scoped->registerItem($item);
        }

        return $scoped;
    }

    public function slots(): SlotRegistry
    {
        return $this->slots;
    }

    public function settingsSchemas(): SettingsFormRegistry
    {
        return $this->settingsSchemas;
    }

    public function placements(): AppPlacementRegistry
    {
        return $this->placements;
    }

    public function register(PanelContribution $contribution): self
    {
        $key = $contribution->moduleId.'#'.self::contributionFingerprint($contribution);
        if (isset($this->registeredContributionKeys[$key])) {
            return $this;
        }
        $this->registeredContributionKeys[$key] = true;

        $this->contributions[$contribution->moduleId][] = $contribution;

        $this->navigation->registerContribution($contribution);
        $this->slots->registerContribution($contribution);

        foreach ($contribution->settings as $setting) {
            $this->settingsSchemas->registerContribution($setting);
        }
        foreach ($contribution->settingsDtoClasses as $dtoClass) {
            $this->settingsSchemas->registerDto($contribution->moduleId, $dtoClass);
        }
        if ($contribution->placements !== []) {
            $this->placements->registerMany($contribution->placements);
        }

        return $this;
    }

    private static function contributionFingerprint(PanelContribution $contribution): string
    {
        $payload = [
            'panels' => $contribution->panels,
            'resources' => $contribution->resources,
            'pages' => $contribution->pages,
            'widgets' => $contribution->widgets,
            'clusters' => $contribution->clusters,
            'requiredFeature' => $contribution->requiredFeature,
            'slotKeys' => array_map(static fn (SlotContribution $s): string => $s->slot.':'.$s->slotKey(), $contribution->slots),
            'settingKeys' => array_map(static fn (SettingsContribution $s): string => $s->key, $contribution->settings),
            'settingsDtoClasses' => $contribution->settingsDtoClasses,
            'navGroupIds' => array_map(static fn (NavGroupContribution $g): string => $g->id, $contribution->navGroups),
            'navItemIds' => array_map(static fn (NavItemContribution $i): string => $i->id, $contribution->navItems),
            'savedViews' => array_map(static fn (SavedViewPreset $v): string => $v->resource.':'.$v->id, $contribution->savedViews),
            'adminAssets' => array_map(static fn (AdminAssetDescriptor $a): string => $a->id, $contribution->adminAssets),
            'placements' => array_map(static fn (AppPlacementDescriptor $p): string => $p->placementId, $contribution->placements),
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    public function has(string $moduleId): bool
    {
        return isset($this->contributions[$moduleId]) && $this->contributions[$moduleId] !== [];
    }

    /** @return list<string> */
    public function moduleIds(): array
    {
        return array_keys($this->contributions);
    }

    /** @return list<PanelContribution> */
    public function contributionsForModule(string $moduleId): array
    {
        return $this->contributions[$moduleId] ?? [];
    }

    /** @return list<PanelContribution> */
    public function allContributions(?string $panelId = null): array
    {
        $all = [];
        foreach ($this->contributions as $moduleContributions) {
            foreach ($moduleContributions as $contribution) {
                if ($panelId !== null && ! $contribution->appliesToPanel($panelId)) {
                    continue;
                }
                $all[] = $contribution;
            }
        }

        return $all;
    }

    public function loadFromCompiledModules(CompiledModules $compiled): self
    {
        foreach ($compiled->modules as $descriptor) {
            $rawProviders = $descriptor->rawMetadata['panelProviders'] ?? null;
            if (! is_array($rawProviders)) {
                continue;
            }

            foreach ($rawProviders as $providerClass) {
                if (! is_string($providerClass) || $providerClass === '') {
                    continue;
                }
                if (is_a($providerClass, ContributesToPanel::class, true)) {
                    $this->register($providerClass::contribution());
                }
            }
        }

        $this->placements->loadFromCompiledModules($compiled);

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

    public function installFeature(string $feature): self
    {
        $this->installedFeatures[$feature] = true;

        return $this;
    }

    /** @return list<string> */
    public function installedFeatures(): array
    {
        return array_keys($this->installedFeatures);
    }

    /** @param list<string> $features */
    public function overrideFeatures(array $features): self
    {
        $this->featureOverrides = array_fill_keys(array_values(array_unique($features)), true);

        return $this;
    }

    public function clearFeatureOverrides(): self
    {
        $this->featureOverrides = null;

        return $this;
    }

    /** @return list<string> */
    public function enabledFeatures(): array
    {
        return array_keys($this->featureOverrides ?? $this->installedFeatures);
    }

    public function hasFeature(string $feature): bool
    {
        return $this->featureOverrides !== null
            ? isset($this->featureOverrides[$feature])
            : isset($this->installedFeatures[$feature]);
    }

    public function isSurfaceFeatureEnabled(string $surfaceClass, ?string $panelId = null): bool
    {
        $found = false;
        foreach ($this->allContributions($panelId) as $contribution) {
            $declares = in_array($surfaceClass, $contribution->resources, true)
                || in_array($surfaceClass, $contribution->pages, true)
                || in_array($surfaceClass, $contribution->widgets, true)
                || in_array($surfaceClass, $contribution->clusters, true);
            if (! $declares) {
                continue;
            }
            $found = true;
            if ($contribution->requiredFeature === null || $this->hasFeature($contribution->requiredFeature)) {
                return true;
            }
        }

        return ! $found;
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
    public function activeContributions(?string $panelId = null): array
    {
        $active = [];
        foreach ($this->allContributions($panelId) as $contribution) {
            if ($contribution->requiredFeature !== null && ! $this->hasFeature($contribution->requiredFeature)) {
                continue;
            }
            $active[] = $contribution;
        }

        return $active;
    }

    /** @return list<SettingsContribution> */
    public function allSettings(?string $panelId = null): array
    {
        $settings = [];
        foreach ($this->activeContributions($panelId) as $contribution) {
            foreach ($contribution->settings as $setting) {
                $settings[] = $setting;
            }
        }

        return $settings;
    }

    /** @return list<string> */
    public function settingCategories(?string $panelId = null): array
    {
        $categories = [];
        foreach ($this->allSettings($panelId) as $setting) {
            if (! in_array($setting->category, $categories, true)) {
                $categories[] = $setting->category;
            }
        }

        return $categories;
    }

    /** @return list<SettingsContribution> */
    public function settingsByCategory(string $category, ?string $panelId = null): array
    {
        return array_values(array_filter(
            $this->allSettings($panelId),
            static fn (SettingsContribution $setting): bool => $setting->category === $category,
        ));
    }

    /** @return list<SettingsContribution> */
    public function searchSettings(string $query, ?string $panelId = null): array
    {
        return array_values(array_filter(
            $this->allSettings($panelId),
            static fn (SettingsContribution $setting): bool => $setting->matchesQuery($query),
        ));
    }

    public function findSetting(string $key, ?string $panelId = null): ?SettingsContribution
    {
        foreach ($this->allSettings($panelId) as $setting) {
            if ($setting->key === $key) {
                return $setting;
            }
        }

        return null;
    }

    /** @return list<SlotContribution> */
    public function slotsFor(string $slotName, ?string $panelId = null): array
    {
        $slots = [];
        foreach ($this->activeContributions($panelId) as $contribution) {
            foreach ($contribution->slots as $slot) {
                if ($slot->slot !== $slotName) {
                    continue;
                }
                if ($slot->requiredFeature !== null && ! $this->hasFeature($slot->requiredFeature)) {
                    continue;
                }
                $slots[] = $slot;
            }
        }
        usort($slots, static fn (SlotContribution $a, SlotContribution $b): int => $b->priority <=> $a->priority);

        return $slots;
    }

    /** @return list<SavedViewPreset> */
    public function savedViewsFor(string $resource, ?string $panelId = null): array
    {
        $views = [];
        foreach ($this->activeContributions($panelId) as $contribution) {
            foreach ($contribution->savedViews as $preset) {
                if ($preset->resource === $resource) {
                    $views[] = $preset;
                }
            }
        }

        return $views;
    }

    /** @return list<AdminAssetDescriptor> */
    public function adminAssets(?string $panelId = null): array
    {
        $assets = [];
        foreach ($this->activeContributions($panelId) as $contribution) {
            foreach ($contribution->adminAssets as $asset) {
                $assets[] = $asset;
            }
        }
        usort($assets, static fn (AdminAssetDescriptor $a, AdminAssetDescriptor $b): int => $a->priority <=> $b->priority);

        return $assets;
    }

    /**
     * Progressive disclosure navigation summary.
     * Minimal 1-site CMS (no forms/store/chat) exposes exactly 7 items.
     *
     * @return list<array{id: string, label: string, group: ?string}>
     */
    public function navigationMenu(): array
    {
        $items = [
            ['id' => 'dashboard', 'label' => 'Dashboard', 'group' => null],
            ['id' => 'pages', 'label' => 'Pages', 'group' => NavigationRegistry::GROUP_CONTENT],
            ['id' => 'menus', 'label' => 'Menus & Sections', 'group' => NavigationRegistry::GROUP_CONTENT],
            ['id' => 'media', 'label' => 'Media Library', 'group' => NavigationRegistry::GROUP_CONTENT],
            ['id' => 'publication', 'label' => 'Publication', 'group' => NavigationRegistry::GROUP_CONTENT],
        ];

        if ($this->hasFeature('store')) {
            $items[] = ['id' => 'catalog', 'label' => 'Catalog', 'group' => NavigationRegistry::GROUP_STORE];
            $items[] = ['id' => 'orders', 'label' => 'Orders', 'group' => NavigationRegistry::GROUP_STORE];
        }

        if ($this->hasFeature('forms')) {
            $items[] = ['id' => 'forms', 'label' => 'Forms', 'group' => NavigationRegistry::GROUP_COMMUNICATIONS];
        }

        if ($this->hasFeature('chat')) {
            $items[] = ['id' => 'chat', 'label' => 'Chats', 'group' => NavigationRegistry::GROUP_COMMUNICATIONS];
        }

        $items[] = ['id' => 'access', 'label' => 'Team & Access', 'group' => NavigationRegistry::GROUP_ACCESS];
        $items[] = ['id' => 'settings', 'label' => 'Settings', 'group' => NavigationRegistry::GROUP_SYSTEM];

        return $items;
    }

    /**
     * Applies all contributions targeting `$panel->getId()` unconditionally (so `route:cache`
     * compiles all installed routes); feature flags are gated dynamically in `canAccess()` /
     * `shouldRegisterNavigation()`. Idempotent per `Panel` instance.
     */
    public function applyToPanel(Panel $panel): void
    {
        if (isset($this->appliedPanels[$panel])) {
            return;
        }
        $this->appliedPanels[$panel] = true;

        $resources = [];
        $pages = [];
        $widgets = [];
        $clusters = [];

        foreach ($this->allContributions($panel->getId()) as $contribution) {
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
