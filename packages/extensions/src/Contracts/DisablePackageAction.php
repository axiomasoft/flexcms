<?php

declare(strict_types=1);

namespace FlexCMS\Extensions\Contracts;

use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/**
 * Allows the host composition root to decorate extension disabling with
 * publication fallback orchestration without Extensions importing Publication or App.
 */
interface DisablePackageAction
{
    /** @param array<string, mixed> $input */
    public function handle(SiteScope $site, Viewer $viewer, array $input): string;
}
