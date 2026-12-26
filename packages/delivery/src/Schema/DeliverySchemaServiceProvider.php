<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use FlexCMS\Delivery\Contracts\InstallationMarkerReader;
use FlexCMS\Delivery\Internal\StoredInstallationMarkerReader;
use FlexCMS\Delivery\Schema\Console\SchemaCommand;
use FlexCMS\Sites\Contracts\ProfileRuntimeContext;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Laravel\SchemaExtensions;
use RuntimeException;

/**
 * Registers DeliverySchemaSets before SchemaSets singleton resolution and exposes the single
 * host CLI command `flexcms:schema`.
 */
final class DeliverySchemaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if ($this->app->resolved(SchemaSets::class)) {
            throw new RuntimeException('DeliverySchemaServiceProvider must register before SchemaSets is resolved.');
        }

        $config = $this->app['config'];
        if (! $config->has('database.connections.control') && is_array($config->get('database.connections.pgsql'))) {
            $pgsql = $config->get('database.connections.pgsql');
            $config->set('database.connections.control', array_merge($pgsql, [
                'host' => getenv('DB_CONTROL_HOST') !== false ? (string) getenv('DB_CONTROL_HOST') : ($pgsql['host'] ?? '127.0.0.1'),
                'port' => getenv('DB_CONTROL_PORT') !== false ? (string) getenv('DB_CONTROL_PORT') : ($pgsql['port'] ?? '5432'),
                'database' => getenv('DB_CONTROL_DATABASE') !== false ? (string) getenv('DB_CONTROL_DATABASE') : 'control',
                'username' => getenv('DB_CONTROL_USERNAME') !== false ? (string) getenv('DB_CONTROL_USERNAME') : ($pgsql['username'] ?? 'postgres'),
                'password' => getenv('DB_CONTROL_PASSWORD') !== false ? (string) getenv('DB_CONTROL_PASSWORD') : ($pgsql['password'] ?? ''),
                'search_path' => getenv('DB_CONTROL_SCHEMA') !== false ? (string) getenv('DB_CONTROL_SCHEMA') : ($pgsql['search_path'] ?? 'public'),
            ]));
        }

        $this->app->bind(InstallationMarkerReader::class, StoredInstallationMarkerReader::class);
        SchemaExtensions::registerProviders($this->app, DeliverySchemaSets::class);
        if ($this->app->bound(ProfileRuntimeContext::class)) {
            $basePath = $this->app->basePath();
            foreach ($this->app->make(ProfileRuntimeContext::class)->schemaModules() as $owner => $version) {
                SchemaExtensions::registerProviders($this->app, ...SchemaComposition::providersFor($owner, $basePath));
            }
        }
    }

    public function boot(): void
    {
        if (class_exists(\FlexCMS\Delivery\Release\WriteBarrier::class)) {
            if ($this->app->bound(\Illuminate\Contracts\Http\Kernel::class)) {
                $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
                if (method_exists($kernel, 'prependMiddleware')) {
                    $kernel->prependMiddleware(\FlexCMS\Delivery\Release\WriteBarrierMiddleware::class);
                }
            }
            if (class_exists(\Illuminate\Queue\Events\JobProcessing::class)) {
                $this->app->make(Dispatcher::class)->listen(\Illuminate\Queue\Events\JobProcessing::class, static function (): void {
                    (new \FlexCMS\Delivery\Release\WriteBarrier())->assertWritable();
                });
            }
            if (class_exists(\Illuminate\Console\Events\CommandStarting::class)) {
                $this->app->make(Dispatcher::class)->listen(\Illuminate\Console\Events\CommandStarting::class, static function (\Illuminate\Console\Events\CommandStarting $event): void {
                    $command = (string) ($event->command ?? '');
                    if (in_array($command, ['flex:extensions:run', 'queue:work', 'queue:listen', 'schedule:run', 'schedule:work'], true)) {
                        (new \FlexCMS\Delivery\Release\WriteBarrier())->assertWritable();
                    }
                });
            }
        }

        if ($this->app->runningInConsole()) {
            $this->app->make(Dispatcher::class)->listen(ArtisanStarting::class, static function (ArtisanStarting $event): void {
                $event->artisan->resolveCommands([SchemaCommand::class]);
            });
        }
    }
}
