<?php

declare(strict_types=1);

namespace Chatom;

use Chatom\Http\Internal\Bootstrap\HttpBootstrap;
use Chatom\Laravel\Registrars\ChatomBindingsRegistrar;
use Chatom\Laravel\Registrars\ChatomConfigRegistrar;
use Chatom\Laravel\Registrars\ChatomExtensionRegistrar;
use Chatom\Laravel\Registrars\ChatomPackmanRegistrar;
use Chatom\Laravel\Registrars\ChatomRuntimeRegistrar;
use Chatom\Schema\Internal\Bootstrap\SchemaBootstrap;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Concerns\RegistersPackageRegistrars;

/** Composition root; register() and boot() delegate to focused PackageRegistrars. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ChatomServiceProvider extends ServiceProvider
{
    use RegistersPackageRegistrars;

    public const array CONFIG_SECTIONS = ChatomConfigRegistrar::SECTIONS;

    /** @var list<class-string> */
    protected const array REGISTRARS = [
        ChatomPackmanRegistrar::class,
        ChatomConfigRegistrar::class,
        ChatomExtensionRegistrar::class,
        ChatomBindingsRegistrar::class,
        ChatomRuntimeRegistrar::class,
    ];

    public function register(): void
    {
        if ($this->app->bound('chatom.provider.registered')) {
            return;
        }
        $this->mergeConfigFrom(__DIR__.'/../config/chatom.php', 'chatom');
        // Host panel provider tag is read here with packman.panels -> packman-panels precedence.
        $this->app->bindIf(ChatomExtensionRegistrar::PROVIDER_TAG, static function (Application $app): string {
            $config = $app->make('config');
            $tag = $config->get('packman.panels.provider_tag', $config->get('packman-panels.provider_tag'));

            return is_string($tag) && $tag !== '' ? $tag : 'packman.panels.providers';
        });
        $this->registerPackageRegistrars();
        $this->app->instance('chatom.provider.registered', true);
    }

    public function boot(): void
    {
        if ($this->app->bound('chatom.provider.booted')) {
            return;
        }
        $this->bootPackageRegistrars();
        SchemaBootstrap::boot($this->app, __DIR__.'/../database/migrations', function (string $path): void {
            $this->loadMigrationsFrom($path);
        });
        HttpBootstrap::boot($this->app, __DIR__.'/../routes', function (string $path): void {
            $this->loadRoutesFrom($path);
        });

        if ($this->app->runningInConsole()) {
            $this->optimizes(optimize: 'chatom:optimize', clear: 'chatom:clear', key: 'chatom');
            $this->publishes([__DIR__.'/../config/chatom.php' => $this->app->configPath('chatom.php')], 'chatom-config');
            $this->app->make(Dispatcher::class)->listen(ArtisanStarting::class, static function (ArtisanStarting $event): void {
                $event->artisan->resolveCommands(ChatomRuntimeRegistrar::consoleCommands($event->artisan->getLaravel()));
            });
        }
        $this->app->instance('chatom.provider.booted', true);
    }
}
