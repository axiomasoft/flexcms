<?php

declare(strict_types=1);

namespace Flex\Extensions\Contracts;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;

/**
 * Transitional marker interface allowing the host composition root to decorate
 * extension disabling with publication fallback orchestration without coupling
 * `core/extensions` to `packages/publication`.
 */
interface DisablePackageAction
{
    /** @param array<string, mixed> $input */
    public function handle(ExecutionContext $site, ?Principal $viewer, array $input): string;
}
