<?php

declare(strict_types=1);

namespace Flex\Tenancy\Laravel;

use Flex\Tenancy\Integration\Enums\WakeupDriver;
use Flex\Tenancy\Laravel\Support\TenancyOptions;
use Packman\Attributes\Internal;
use Packman\Foundation\Contracts\PackageRegistrar;

#[Internal]
final class RegistrarFactory
{
    /** @return list<PackageRegistrar> */
    public static function forOptions(TenancyOptions $options): array
    {
        $registrars = [
            new RuntimeRegistrar,
            new ProvisioningRegistrar,
            new IdentityRegistrar,
            new WorkspaceRegistrar,
            new DomainTrustRegistrar,
            new ConsoleRegistrar,
            new HttpRegistrar,
            new EventsRegistrar,
        ];

        if ($options->oidcEnabled) {
            $registrars[] = new AuthenticationRegistrar;
        }

        if ($options->wakeupDriver === WakeupDriver::RootRegistry) {
            $registrars[] = new WakeupRegistrar;
        }

        return $registrars;
    }
}
