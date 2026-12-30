<?php

declare(strict_types=1);

namespace FlexCMS\Foundation;

use FlexCMS\Foundation\Audit\Laravel\AuditRegistrar;
use FlexCMS\Foundation\Config\Laravel\ConfigRegistrar;
use FlexCMS\Foundation\Context\Laravel\ContextRegistrar;
use FlexCMS\Foundation\Data\Laravel\DataRegistrar;
use FlexCMS\Foundation\Database\Laravel\DatabaseRegistrar;
use FlexCMS\Foundation\Departments\Laravel\DepartmentsRegistrar;
use FlexCMS\Foundation\Errors\Internal\PackageProblemDefinitions;
use FlexCMS\Foundation\Features\Laravel\FeaturesRegistrar;
use FlexCMS\Foundation\Foundation\Laravel\ConsoleRegistrar;
use FlexCMS\Foundation\Foundation\Laravel\PackmanRegistrar;
use FlexCMS\Foundation\Messaging\Laravel\MessagingRegistrar;
use FlexCMS\Foundation\Observability\Laravel\ObservabilityRegistrar;
use FlexCMS\Foundation\Settings\Laravel\SettingsRegistrar;
use FlexCMS\Foundation\Storage\Laravel\StorageRegistrar;
use FlexCMS\Foundation\Time\Laravel\TimeRegistrar;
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
