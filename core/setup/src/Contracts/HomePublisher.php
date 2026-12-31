<?php

declare(strict_types=1);

namespace Flex\Setup\Contracts;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Setup\InstallPlan;

/**
 * Host-bound step publishing the initial home page after installation without
 * coupling `packages/setup` to `packages/content` or `packages/publication`.
 */
interface HomePublisher
{
    /** @return array<string, mixed> */
    public function handle(InstallPlan $plan, ExecutionContext $site, Principal $viewer): array;
}
