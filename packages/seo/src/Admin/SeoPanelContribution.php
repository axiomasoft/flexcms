<?php

declare(strict_types=1);

namespace Flex\Seo\Admin;

use Flex\AdminKit\Assets\AdminAsset;
use Flex\AdminKit\Contracts\WithAdminAssets;
use Flex\Panels\Contracts\ContributesToPanel;
use Flex\Panels\Data\NavGroupContribution;
use Flex\Panels\Data\NavItemContribution;
use Flex\Panels\Data\NavTarget;
use Flex\Panels\Data\PanelContribution;
use Flex\Panels\Data\SettingsContribution;
use Flex\Panels\Data\SlotContribution;
use Flex\Panels\Enums\SlotConsistency;
use Flex\Panels\Registries\NavigationRegistry;
use Flex\Seo\Operations\UpdateSeoMetaOperation;
use Flex\Seo\Settings\SeoSettingsDto;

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
