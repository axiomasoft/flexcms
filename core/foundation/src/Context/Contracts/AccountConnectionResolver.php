<?php

declare(strict_types=1);

namespace Flex\Foundation\Context\Contracts;

use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\DatabaseConnectionConfig;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Host-owned, verified database identity used to admit account-scoped work.
 * A Tenant host derives this projection from its trusted resource binding;
 * resolving an identity never switches, provisions or opens a connection.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface AccountConnectionResolver
{
    public function resolve(AccountRef $account): DatabaseConnectionConfig;
}
