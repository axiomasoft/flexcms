<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Laravel;

use FlexCMS\Tenancy\Account\Contracts\AccountRead;
use FlexCMS\Tenancy\Account\Internal\SqlAccountRead;
use FlexCMS\Tenancy\Identity\Contracts\MembershipProjection;
use FlexCMS\Tenancy\Identity\Internal\Membership\ApplyMembershipProjection;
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
