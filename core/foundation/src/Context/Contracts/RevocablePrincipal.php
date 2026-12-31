<?php

declare(strict_types=1);

namespace Flex\Foundation\Context\Contracts;

/**
 * A principal whose access can be withdrawn while a session is still open.
 * Access checks deny it from the next decision on, whichever route or channel asks.
 */
interface RevocablePrincipal extends Principal
{
    public function mayAct(): bool;
}
