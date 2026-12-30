<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields;

use FlexCMS\CustomFields\Errors\Internal\PackageProblemDefinitions;
use FlexCMS\CustomFields\Internal\CustomFieldsSchemaSets;
use FlexCMS\CustomFields\Laravel\FieldBindingsRegistrar;
use FlexCMS\CustomFields\Schemas\Laravel\FieldSchemaRegistrar;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Errors\Laravel\ProblemDefinitions;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class CustomFieldsServiceProvider extends ServiceProvider
{
    /** @var list<class-string<PackageRegistrar>> */
    private const array REGISTRARS = [
        FieldBindingsRegistrar::class,
        FieldSchemaRegistrar::class,
    ];

    #[Override]
    public function register(): void
    {
        $this->app->tag([CustomFieldsSchemaSets::class], SchemaSetProvider::class);

        ProblemDefinitions::register(app: $this->app, composerManifest: __DIR__.'/../composer.json', provider: PackageProblemDefinitions::class);

        $this->mergeConfigFrom(__DIR__.'/../config/corex-custom-fields.php', 'corex-custom-fields');

        foreach (self::REGISTRARS as $registrar) {
            (new $registrar)->register($this->app);
        }
    }

    public function boot(): void
    {
        foreach (self::REGISTRARS as $registrar) {
            (new $registrar)->boot($this->app);
        }
    }
}
