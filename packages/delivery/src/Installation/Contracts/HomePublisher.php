<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Installation\Contracts;

use FlexCMS\Delivery\Installation\InstallPlan;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/**
 * Host-bound step publishing the initial home page after installation without
 * coupling `packages/delivery` to `packages/content` or `packages/publication`.
 */
interface HomePublisher
{
    /** @return array<string, mixed> */
    public function handle(InstallPlan $plan, SiteScope $site, Viewer $viewer): array;
}
