<?php

declare(strict_types=1);

namespace Flex\Tenancy\Membership\Internal\Switcher;

use Flex\Tenancy\Membership\Contracts\AccountsReadTransport;
use Flex\Tenancy\Membership\Data\AccountsQuery;
use Flex\Tenancy\Membership\Data\AvailableAccounts;
use Flex\Tenancy\Membership\Internal\Transport\StrictTransport;
use Packman\Attributes\Internal;

/** @internal Explicitly composed accounts profile; never provider-registered. */
#[Internal]
final readonly class StrictAccountsTransport implements AccountsReadTransport
{
    public function __construct(private StrictTransport $transport, private string $accountsUri) {}

    public function accountsFor(AccountsQuery $query): AvailableAccounts
    {
        return $this->transport->accountsFor(query: $query, accountsUri: $this->accountsUri);
    }
}
