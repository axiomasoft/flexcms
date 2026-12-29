<?php

declare(strict_types=1);

namespace Packman\Doctor\Laravel;

use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Doctor\Checks\ConfigValidCheck;
use Packman\Doctor\Checks\SchemaStatusCheck;
use Packman\Doctor\Contracts\DoctorRegistryContract;
use Packman\Doctor\Contracts\DoctorRunner;
use Packman\Doctor\Doctor;
use Packman\Doctor\Internal\DoctorReportBuilder;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class DoctorRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    #[Override]
    public function register(Application $app): void
    {
        $app->singletonIf(ContainerDoctorRegistry::class, static fn (Application $app): ContainerDoctorRegistry => new ContainerDoctorRegistry($app));

        if (! $app->bound(DoctorRegistryContract::class)) {
            $app->alias(ContainerDoctorRegistry::class, DoctorRegistryContract::class);
        }

        $app->singletonIf(DoctorReportBuilder::class);
        $app->singletonIf(Doctor::class, static fn (Application $app): Doctor => new Doctor($app->make(DoctorRegistryContract::class)));

        if (! $app->bound(DoctorRunner::class)) {
            $app->alias(Doctor::class, DoctorRunner::class);
        }

        $app->singletonIf(ConfigValidCheck::class);
        $app->singletonIf(SchemaStatusCheck::class);
        $app->tag([ConfigValidCheck::class, SchemaStatusCheck::class], DoctorChecks::TAG);
    }
}
