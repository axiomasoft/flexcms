<?php

declare(strict_types=1);

namespace Flex\Foundation;

use Flex\Foundation\Audit\Laravel\AuditRegistrar;
use Flex\Foundation\Config\Laravel\ConfigRegistrar;
use Flex\Foundation\Context\Laravel\ContextRegistrar;
use Flex\Foundation\Data\Laravel\DataRegistrar;
use Flex\Foundation\Database\Laravel\DatabaseRegistrar;
use Flex\Foundation\Departments\Laravel\DepartmentsRegistrar;
use Flex\Foundation\Errors\Internal\PackageProblemDefinitions;
use Flex\Foundation\Features\Laravel\FeaturesRegistrar;
use Flex\Foundation\Foundation\Laravel\ConsoleRegistrar;
use Flex\Foundation\Foundation\Laravel\PackmanRegistrar;
use Flex\Foundation\Messaging\Laravel\MessagingRegistrar;
use Flex\Foundation\Observability\Laravel\ObservabilityRegistrar;
use Flex\Foundation\Settings\Laravel\SettingsRegistrar;
use Flex\Foundation\Storage\Laravel\StorageRegistrar;
use Flex\Foundation\Time\Laravel\TimeRegistrar;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Errors\Laravel\ProblemDefinitions;
use Packman\Foundation\Concerns\RegistersPackageRegistrars;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Modules\ModulesServiceProvider;
use Packman\PackmanServiceProvider;
use Packman\Schema\Laravel\SchemaServiceProvider;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class CoreServiceProvider extends ServiceProvider
{
    use RegistersPackageRegistrars;

    /** @var list<class-string<PackageRegistrar>> */
    protected const array REGISTRARS = [
        ObservabilityRegistrar::class,
        ConfigRegistrar::class,
        ContextRegistrar::class,
        DataRegistrar::class,
        DatabaseRegistrar::class,
        MessagingRegistrar::class,
        SettingsRegistrar::class,
        AuditRegistrar::class,
        FeaturesRegistrar::class,
        DepartmentsRegistrar::class,
        StorageRegistrar::class,
        TimeRegistrar::class,
        PackmanRegistrar::class,
        ConsoleRegistrar::class,
    ];

    #[Override]
    public function register(): void
    {
        ProblemDefinitions::register(app: $this->app, composerManifest: __DIR__.'/../composer.json', provider: PackageProblemDefinitions::class);

        $this->mergeConfigFrom(__DIR__.'/../config/corex.php', 'corex');

        $this->registerPackageRegistrars();

        $this->app->register(PackmanServiceProvider::class);
        $this->app->register(SchemaServiceProvider::class);

        $this->app->register(ModulesServiceProvider::class);
    }

    public function boot(): void
    {
        $this->bootPackageRegistrars();

        $this->publishes([
            __DIR__.'/../config/corex.php' => config_path('corex.php'),
        ], 'corex-config');
    }
}
