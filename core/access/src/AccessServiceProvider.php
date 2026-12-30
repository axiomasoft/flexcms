<?php

declare(strict_types=1);

namespace FlexCMS\Access;

use AzGuard\AzGuardServiceProvider;
use AzGuard\Scopes\ScopesServiceProvider;
use FlexCMS\Access\Laravel\AccessBindingsRegistrar;
use FlexCMS\Access\Laravel\AccessIntegrationRegistrar;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class AccessServiceProvider extends ServiceProvider
{
    /** @var list<class-string<PackageRegistrar>> */
    private const array REGISTRARS = [
        AccessBindingsRegistrar::class,
        AccessIntegrationRegistrar::class,
    ];

    #[Override]
    public function register(): void
    {
        $this->app->register(AzGuardServiceProvider::class);
        if (class_exists(ScopesServiceProvider::class)) {
            $this->app->register(ScopesServiceProvider::class);
        }

        $this->mergeConfigFrom(__DIR__.'/../config/corex-access.php', 'corex-access');

        foreach (self::REGISTRARS as $registrar) {
            (new $registrar)->register($this->app);
        }
    }

    public function boot(): void
    {
        foreach (self::REGISTRARS as $registrar) {
            (new $registrar)->boot($this->app);
        }

        $this->publishes([
            __DIR__.'/../config/corex-access.php' => config_path('corex-access.php'),
        ], 'corex-access-config');
    }
}
