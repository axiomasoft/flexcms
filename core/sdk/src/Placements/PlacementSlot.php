<?php

declare(strict_types=1);

namespace FlexCMS\Sdk\Placements;

/**
 * Unified platform shell UI slots (SDK contract) for native modules, verticals and federated sibling apps.
 */
enum PlacementSlot: string
{
    case LEFT_NAV_PRIMARY = 'left_nav_primary';
    case LEFT_NAV_APPS = 'left_nav_apps';
    case ENTITY_CARD_TAB = 'entity_card_tab';
    case ENTITY_CARD_ACTION = 'entity_card_action';
    case ENTITY_TIMELINE_WIDGET = 'entity_timeline_widget';
    case DASHBOARD_WIDGET = 'dashboard_widget';
    case SETTINGS_SECTION = 'settings_section';
    case TOPBAR_QUICK_ACTION = 'topbar_quick_action';
    case IFRAME_FULLPAGE = 'iframe_fullpage';

    /**
     * Whether the slot renders inside an entity card and therefore targets explicit entity types.
     */
    #[\NoDiscard]
    public function isEntityScoped(): bool
    {
        return $this === self::ENTITY_CARD_TAB
            || $this === self::ENTITY_CARD_ACTION
            || $this === self::ENTITY_TIMELINE_WIDGET;
    }
}
