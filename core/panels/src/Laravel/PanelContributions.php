<?php

declare(strict_types=1);

namespace Flex\Panels\Laravel;

use Flex\Foundation\Modules\Contracts\WithPanelContributions;
use Flex\Panels\Registries\PanelContributionRegistry;
use Illuminate\Contracts\Container\Container;

/** A package can be mounted before or after an isolated panel registry is resolved. */
final class PanelContributions
{
    /** @param class-string<WithPanelContributions> $module */
    public static function register(Container $app, string $module, ?string $feature = null): void
    {
        $attach = static function (PanelContributionRegistry $registry) use ($module, $feature): void {
            if ($feature !== null) {
                $registry->installFeature($feature);
            }

            $registry->registerModule($module);
        };

        $app->afterResolving(PanelContributionRegistry::class, $attach);
        if ($app->resolved(PanelContributionRegistry::class)) {
            $attach($app->make(PanelContributionRegistry::class));
        }
    }
}
