<?php

declare(strict_types=1);

namespace Flex\Panels\Concerns;

use Flex\Panels\Registries\PanelContributionRegistry;

/**
 * Dynamically hides navigation items when the owning module's required feature flag is disabled,
 * without freezing feature flags into `route:cache` or overriding AzGuard/Packman protected methods.
 */
trait GatesNavigationByFeature
{
    public static function shouldRegisterNavigation(): bool
    {
        if (! parent::shouldRegisterNavigation()) {
            return false;
        }

        if (function_exists('app') && app()->bound(PanelContributionRegistry::class)) {
            return app(PanelContributionRegistry::class)->isSurfaceFeatureEnabled(static::class);
        }

        return true;
    }
}
