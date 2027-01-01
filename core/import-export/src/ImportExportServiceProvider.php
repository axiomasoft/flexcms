<?php

declare(strict_types=1);

namespace Flex\ImportExport;

use Flex\Foundation\Config\Laravel\Configuration;
use Flex\ImportExport\Internal\ImportExportBindings;
use Flex\ImportExport\Internal\ImportExportOptions;
use Flex\ImportExport\Internal\ImportExportSchemaSets;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ImportExportServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->tag([ImportExportSchemaSets::class], SchemaSetProvider::class);

        $this->mergeConfigFrom(__DIR__.'/../config/flex-import-export.php', 'flex-import-export');
        Configuration::bind($this->app, 'flex-import-export', ImportExportOptions::class, ImportExportOptions::fromArray(...));
        ImportExportBindings::register($this->app);
    }

    public function boot(): void
    {
        $this->app->make(ImportExportOptions::class);
    }
}
