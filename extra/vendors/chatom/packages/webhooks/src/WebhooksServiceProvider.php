<?php

declare(strict_types=1);

namespace Chatom\Webhooks;

use Chatom\Webhooks\Laravel\Registrars\WebhooksBindingsRegistrar;
use Chatom\Webhooks\Laravel\Registrars\WebhooksExtensionRegistrar;
use Illuminate\Support\ServiceProvider;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Concerns\RegistersPackageRegistrars;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Schema\SchemaMigrationGuard;

/**
 * Webhooks package service provider. Delegates wiring to focused PackageRegistrars.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class WebhooksServiceProvider extends ServiceProvider
{
    use RegistersPackageRegistrars;

    public const array CONFIG_SECTIONS = WebhooksPlugin::CONFIG_SECTIONS;

    /** @var list<class-string> */
    protected const array REGISTRARS = [
        WebhooksExtensionRegistrar::class,
        WebhooksBindingsRegistrar::class,
    ];

    public function register(): void
    {
        $this->registerPackageRegistrars();
    }

    public function boot(): void
    {
        $this->bootPackageRegistrars();
        if (SchemaMigrationGuard::shouldAutoLoad($this->app)
            && $this->app->make(PluginInspector::class)->facetsOf(WebhooksPlugin::ID) !== null) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/chatom-webhooks.php' => $this->app->configPath('chatom-webhooks.php')], 'chatom-webhooks-config');
        }
    }
}
