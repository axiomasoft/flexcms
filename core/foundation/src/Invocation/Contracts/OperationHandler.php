<?php

declare(strict_types=1);

namespace Flex\Foundation\Invocation\Contracts;

use Packman\Attributes\Internal;

/**
 * Low-level handler of one API operation for dynamic or gateway dispatch.
 *
 * Module operations and declared tools should declare a typed `handle()` method
 * instead of implementing this internal contract.
 */
#[Internal]
interface OperationHandler
{
    /**
     * Map validated input to module-owned DTOs/Actions. Context is separate from untrusted input.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $parameters
     * @return array<string, mixed>|list<mixed>
     */
    public function handle(RequestContext $context, array $input, array $parameters): array;
}
