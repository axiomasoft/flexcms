<?php

declare(strict_types=1);

namespace App\Composition\Tenancy;

use Flex\Identity\Data\AdminTenant;
use Flex\Tenancy\Account\Laravel\AccountRelations;
use Illuminate\Support\ServiceProvider;

/** Compose the two optional modules without importing either one in the other. */
final class AccountAuthorizationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->instance(AdminTenant::class, new AdminTenant(
            model: AccountRelations::modelClass(),
            resolver: BoundAccount::class,
            membership: AccountStaffMembership::class,
        ));
    }
}
