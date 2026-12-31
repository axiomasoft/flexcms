<?php

declare(strict_types=1);

namespace Flex\Tenancy\Laravel;

use Flex\Foundation\Context\Contracts\IdentityPasswordRehasher;
use Flex\Foundation\Context\Contracts\TenancyManager;
use Flex\Tenancy\Account\Contracts\AccountRead;
use Flex\Tenancy\Identity\Contracts\IdentitySyncer;
use Flex\Tenancy\Identity\Internal\DatabaseIdentitySyncer;
use Flex\Tenancy\Laravel\Support\TenancyOptions;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;
use Psr\Clock\ClockInterface;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class IdentityRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    #[Override]
    public function register(Application $app): void
    {
        $app->singleton(
            DatabaseIdentitySyncer::class,
            static fn (Application $app): DatabaseIdentitySyncer => new DatabaseIdentitySyncer(
                centralConnection: $app->make(TenancyOptions::class)->centralConnection,
                tenancy: $app->make(TenancyManager::class),
                accounts: $app->make(AccountRead::class),
                connections: $app->make(ConnectionResolverInterface::class),
                clock: $app->make(ClockInterface::class),
                events: $app->make(Dispatcher::class),
                application: static fn (): Container => Container::getInstance(),
            ),
        );
        $app->singleton(IdentitySyncer::class, static fn (Application $app): DatabaseIdentitySyncer => $app->make(DatabaseIdentitySyncer::class));

        if (! $app->bound(IdentityPasswordRehasher::class)) {
            $app->singleton(IdentityPasswordRehasher::class, static fn (Application $app): DatabaseIdentitySyncer => $app->make(DatabaseIdentitySyncer::class));
        }
    }
}
