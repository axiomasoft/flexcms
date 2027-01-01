<?php

declare(strict_types=1);

namespace Flex\Panels\Registries;

use Filament\Panel;
use Filament\Widgets\Widget;
use Flex\Foundation\Modules\Contracts\WithPanelContributions;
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
use InvalidArgumentException;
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

    /** @var array<string, true> Module definitions already supplied by cache or provider. */
    private array $loadedModules = [];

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

    /** @var array<string, ?string> First-registered required feature per surface class across all panels. */
    private array $surfaceFeatures = [];

    /** @var array<string, array<string, ?string>> First-registered required feature per panel ID and surface class. */
    private array $panelSurfaceFeatures = [];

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

        foreach ([
            ...$contribution->resources,
            ...$contribution->pages,
            ...$contribution->widgets,
            ...$contribution->clusters,
        ] as $surfaceClass) {
            if (! array_key_exists($surfaceClass, $this->surfaceFeatures)) {
                $this->surfaceFeatures[$surfaceClass] = $contribution->requiredFeature;
            }
            foreach ($contribution->panels as $panelId) {
                if (! array_key_exists($surfaceClass, $this->panelSurfaceFeatures[$panelId] ?? [])) {
                    $this->panelSurfaceFeatures[$panelId][$surfaceClass] = $contribution->requiredFeature;
                }
            }
        }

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
            $this->registerContributors($descriptor->name, $descriptor->panelContributions);
            $this->loadedModules[$descriptor->class] = true;
        }

        $this->placements->loadFromCompiledModules($compiled);

        return $this;
    }

    /**
     * A cold or isolated application has no compiled registry. Read the same
     * declaration in that case, without instantiating modules on the warm path.
     *
     * @param  class-string<WithPanelContributions>  $module
     */
    public function registerModule(string $module): void
    {
        if (isset($this->loadedModules[$module])) {
            return;
        }

        $definition = new $module;
        $this->registerContributors($definition->manifest()->composerName, $definition->panelContributions());
        $this->loadedModules[$module] = true;
    }

    /** @param list<class-string> $classes */
    public function registerContributors(string $moduleId, array $classes): void
    {
        foreach ($classes as $class) {
            if (! is_a($class, ContributesToPanel::class, true)) {
                throw new InvalidArgumentException("Invalid panel contributor $class for $moduleId.");
            }
            $contribution = $class::contribution();
            if ($contribution->moduleId !== $moduleId) {
                throw new InvalidArgumentException("Panel contributor $class does not belong to $moduleId.");
            }

            $this->register($contribution);
        }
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
        $index = $panelId === null
            ? $this->surfaceFeatures
            : ($this->panelSurfaceFeatures[$panelId] ?? []);

        if (! array_key_exists($surfaceClass, $index)) {
            return true;
        }

        $requiredFeature = $index[$surfaceClass];

        return $requiredFeature === null || $this->hasFeature($requiredFeature);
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
        return $this->slots->slotsFor($slotName, featureChecker: $this->hasFeature(...), panelId: $panelId);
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

        $navigationItems = $this->navigation->filamentNavigationItems($panel->getId());
        if ($navigationItems !== []) {
            $panel->navigationItems($navigationItems);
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
