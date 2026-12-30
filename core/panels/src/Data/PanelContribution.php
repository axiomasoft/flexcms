<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Data;

use FlexCMS\Sdk\Placements\AppPlacementDescriptor;
use FlexCMS\Sdk\Settings\SettingsDtoContract;

final readonly class PanelContribution
{
    /**
     * @param  list<class-string>  $resources
     * @param  list<class-string>  $pages
     * @param  list<class-string>  $widgets
     * @param  list<class-string>  $clusters
     * @param  list<SettingsContribution>  $settings
     * @param  list<SlotContribution>  $slots
     * @param  list<SavedViewPreset>  $savedViews
     * @param  list<string>  $panels
     * @param  list<NavGroupContribution>  $navGroups
     * @param  list<NavItemContribution>  $navItems
     * @param  list<class-string<SettingsDtoContract>>  $settingsDtoClasses
     * @param  list<AdminAssetDescriptor>  $adminAssets
     * @param  list<AppPlacementDescriptor>  $placements
     */
    public function __construct(
        public string $moduleId,
        public array $resources = [],
        public array $pages = [],
        public array $widgets = [],
        public array $clusters = [],
        public array $settings = [],
        public array $slots = [],
        public array $savedViews = [],
        public ?string $requiredFeature = null,
        public array $panels = ['admin'],
        public array $navGroups = [],
        public array $navItems = [],
        public array $settingsDtoClasses = [],
        public array $adminAssets = [],
        public array $placements = [],
    ) {}

    public function appliesToPanel(string $panelId): bool
    {
        return in_array($panelId, $this->panels, true);
    }
}
