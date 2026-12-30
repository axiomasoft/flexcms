<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Data;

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
    ) {}
}
