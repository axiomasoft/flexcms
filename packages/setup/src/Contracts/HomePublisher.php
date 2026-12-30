<?php

declare(strict_types=1);

namespace FlexCMS\Setup\Contracts;

use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Setup\InstallPlan;

/**
 * Host-bound step publishing the initial home page after installation without
 * coupling `packages/setup` to `packages/content` or `packages/publication`.
 */
interface HomePublisher
{
    /** @return array<string, mixed> */
    public function handle(InstallPlan $plan, ExecutionContext $site, Principal $viewer): array;
}
