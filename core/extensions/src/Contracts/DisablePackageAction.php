<?php

declare(strict_types=1);

namespace Flex\Extensions\Contracts;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;

/** The host may follow a successful disable with publication fallback. */
interface DisablePackageAction
{
    /** @param array<string, mixed> $input */
    public function handle(ExecutionContext $site, ?Principal $viewer, array $input): string;
}
