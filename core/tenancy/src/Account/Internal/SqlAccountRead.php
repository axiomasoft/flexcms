<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Account\Internal;

use FlexCMS\Foundation\Context\Data\AccountRef;
use FlexCMS\Tenancy\Account\Contracts\AccountRead;
use FlexCMS\Tenancy\Account\Internal\Models\Account;
use Packman\Attributes\Internal;

#[Internal]
final class SqlAccountRead implements AccountRead
{
    public function ownerIdentityId(string $accountId, ?string $connectionName = null): ?string
    {
        $account = Account::on($connectionName)->find($accountId);

        return $account?->owner_identity_id;
    }

    public function find(string $accountId, ?string $connectionName = null): ?AccountRef
    {
        $account = Account::on($connectionName)->find($accountId);

        return $account === null ? null : new AccountRef(
            id: $account->id, slug: ($account->slug ?? ''),
            status: $account->status, features: [], limits: [],
        );
    }
}
