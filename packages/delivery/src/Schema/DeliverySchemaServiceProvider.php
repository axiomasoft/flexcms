<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use FlexCMS\Delivery\Contracts\InstallationMarkerReader;
use FlexCMS\Delivery\Internal\StoredInstallationMarkerReader;
use FlexCMS\Delivery\Release\WriteBarrier;
use FlexCMS\Delivery\Release\WriteBarrierMiddleware;
use FlexCMS\Delivery\Schema\Console\SchemaCommand;
use FlexCMS\Delivery\Schema\Contracts\VendorMigrationResolver;
use FlexCMS\Sites\Contracts\ProfileRuntimeContext;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Queue\Events\JobProcessing;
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

        $config = $this->app->make(Repository::class);
        $pgsql = $config->get('database.connections.pgsql');
        if (! $config->has('database.connections.control') && is_array($pgsql)) {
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
        $legacyTags = $config->get('corex-schema.legacy_resolver_tags', []);
        if (! is_array($legacyTags)) {
            $legacyTags = [];
        }
        $legacyTag = VendorMigrationResolver::class;
        if (! in_array($legacyTag, $legacyTags, true)) {
            $legacyTags[] = $legacyTag;
            $config->set('corex-schema.legacy_resolver_tags', $legacyTags);
        }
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
        if (class_exists(WriteBarrier::class)) {
            if ($this->app->bound(Kernel::class)) {
                $this->prependWriteBarrier($this->app->make(Kernel::class));
            }
            if (class_exists(JobProcessing::class)) {
                $this->app->make(Dispatcher::class)->listen(JobProcessing::class, static function (): void {
                    (new WriteBarrier)->assertWritable();
                });
            }
            if (class_exists(CommandStarting::class)) {
                $this->app->make(Dispatcher::class)->listen(CommandStarting::class, static function (CommandStarting $event): void {
                    $command = $event->command ?? '';
                    if (in_array($command, ['flex:extensions:run', 'queue:work', 'queue:listen', 'schedule:run', 'schedule:work'], true)) {
                        (new WriteBarrier)->assertWritable();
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

    private function prependWriteBarrier(Kernel $kernel): void
    {
        if ($kernel instanceof \Illuminate\Foundation\Http\Kernel) {
            $kernel->prependMiddleware(WriteBarrierMiddleware::class);
        }
    }
}
