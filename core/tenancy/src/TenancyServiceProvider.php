<?php

declare(strict_types=1);

namespace Flex\Tenancy;

use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Tenancy\Errors\Internal\PackageProblemDefinitions;
use Flex\Tenancy\Internal\TenancySchemaSets;
use Flex\Tenancy\Laravel\RegistrarFactory;
use Flex\Tenancy\Laravel\Support\TenancyConfigSection;
use Flex\Tenancy\Laravel\Support\TenancyOptions;
use Flex\Tenancy\Laravel\TenancyPortBindings;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Contracts\ConfigReportSectionInterface as ConfigReportSection;
use Packman\Errors\Laravel\ProblemDefinitions;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class TenancyServiceProvider extends ServiceProvider
{
    /** @var list<PackageRegistrar> */
    private array $registrars = [];

    #[Override]
    public function register(): void
    {
        $this->app->tag([TenancySchemaSets::class], SchemaSetProvider::class);

        ProblemDefinitions::register(app: $this->app, composerManifest: __DIR__.'/../composer.json', provider: PackageProblemDefinitions::class);

        TenancyPortBindings::register($this->app);

        $this->app->tag([TenancyConfigSection::class], ConfigReportSection::class);

        $this->mergeConfigFrom(__DIR__.'/../config/flex-tenancy.php', 'flex-tenancy');

        Configuration::bind($this->app, 'flex-tenancy', TenancyOptions::class, TenancyOptions::fromArray(...));

        // Resolve once after defaults are merged. Registration and boot must see the same feature set.
        $this->registrars = RegistrarFactory::forOptions($this->app->make(TenancyOptions::class));
        foreach ($this->registrars as $registrar) {
            $registrar->register($this->app);
        }
    }

    public function boot(): void
    {

        $this->publishes([
            __DIR__.'/../config/flex-tenancy.php' => config_path('flex-tenancy.php'),
        ], 'flex-tenancy-config');

        foreach ($this->registrars as $registrar) {
            $registrar->boot($this->app);
        }
    }
}
