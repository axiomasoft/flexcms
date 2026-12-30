<?php

declare(strict_types=1);

namespace FlexCMS\Seo\Admin;

use FlexCMS\AdminKit\Assets\AdminAsset;
use FlexCMS\AdminKit\Contracts\WithAdminAssets;
use FlexCMS\Panels\Contracts\ContributesToPanel;
use FlexCMS\Panels\Data\NavGroupContribution;
use FlexCMS\Panels\Data\NavItemContribution;
use FlexCMS\Panels\Data\NavTarget;
use FlexCMS\Panels\Data\PanelContribution;
use FlexCMS\Panels\Data\SettingsContribution;
use FlexCMS\Panels\Data\SlotContribution;
use FlexCMS\Panels\Enums\SlotConsistency;
use FlexCMS\Panels\Registries\NavigationRegistry;
use FlexCMS\Seo\Operations\UpdateSeoMetaOperation;
use FlexCMS\Seo\Settings\SeoSettingsDto;

/**
 * Declarative, offline-compilable panel contribution for built-in `packages/seo`
 * matching `golden-vectors/admin-kit-contribution.json` (ADR-007, K09, K10).
 */
final class SeoPanelContribution implements ContributesToPanel, WithAdminAssets
{
    public static function contribution(): PanelContribution
    {
        return new PanelContribution(
            moduleId: 'flexcms/seo',
            pages: [
                SeoOverviewPage::class,
            ],
            settings: [
                new SettingsContribution(
                    key: 'seo.robots_indexing',
                    category: 'seo',
                    label: 'Search Indexing',
                    description: 'Default robots meta indexing policy.',
                    keywords: ['seo', 'robots', 'meta', 'sitemap'],
                    value: true,
                ),
            ],
            slots: [
                new SlotContribution(
                    slot: SeoMetaTabSlot::HOST_REGION,
                    component: SeoMetaTabSlot::class,
                    priority: 80,
                    permission: UpdateSeoMetaOperation::PERMISSION,
                    id: SeoMetaTabSlot::SLOT_ID,
                    labelKey: 'seo::tabs.meta',
                    renderers: [
                        'filament' => SeoMetaTabSlot::class,
                        'vue' => 'seo/meta-tab',
                    ],
                    writeOperationId: UpdateSeoMetaOperation::OPERATION_ID,
                    consistency: SlotConsistency::Atomic,
                    version: 1,
                ),
            ],
            panels: ['admin'],
            navGroups: [
                new NavGroupContribution(
                    id: 'seo',
                    labelKey: 'seo::nav.group',
                    fallbackLabel: 'SEO',
                    after: NavigationRegistry::GROUP_CONTENT,
                ),
            ],
            navItems: [
                new NavItemContribution(
                    id: 'seo.overview',
                    groupId: 'seo',
                    labelKey: 'seo::nav.overview',
                    target: NavTarget::page(SeoOverviewPage::class),
                    fallbackLabel: 'Overview',
                    icon: 'heroicon-o-magnifying-glass-circle',
                    requiredPermission: 'seo.settings.manage',
                ),
            ],
            settingsDtoClasses: [
                SeoSettingsDto::class,
            ],
        );
    }

    /** @return list<AdminAsset> */
    public function adminAssets(): array
    {
        return [
            AdminAsset::script(
                moduleId: 'flexcms/seo',
                id: 'seo-preview',
                source: 'resources/admin-dist/seo-preview.js',
                panelIds: ['admin'],
            ),
            AdminAsset::style(
                moduleId: 'flexcms/seo',
                id: 'seo-preview-css',
                source: 'resources/admin-dist/seo-preview.css',
                panelIds: ['admin'],
            ),
        ];
    }
}
