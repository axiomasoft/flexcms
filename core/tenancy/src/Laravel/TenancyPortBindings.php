<?php

declare(strict_types=1);

namespace Flex\Tenancy\Laravel;

use Flex\Tenancy\Account\Contracts\AccountRead;
use Flex\Tenancy\Account\Internal\SqlAccountRead;
use Flex\Tenancy\Identity\Contracts\MembershipProjection;
use Flex\Tenancy\Identity\Internal\Membership\ApplyMembershipProjection;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Registers the owning package's call ports with their private implementations. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class TenancyPortBindings
{
    public static function register(Application $app): void
    {
        $app->bind(MembershipProjection::class, static fn (Application $app): MembershipProjection => $app->make(ApplyMembershipProjection::class));
        $app->bind(AccountRead::class, SqlAccountRead::class);
    }
}
