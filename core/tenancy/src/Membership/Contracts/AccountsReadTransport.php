<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Membership\Contracts;

use FlexCMS\Tenancy\Membership\Data\AccountsQuery;
use FlexCMS\Tenancy\Membership\Data\AvailableAccounts;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface AccountsReadTransport
{
    public function accountsFor(AccountsQuery $query): AvailableAccounts;
}
