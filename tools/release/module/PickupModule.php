<?php

declare(strict_types=1);

namespace FlexCMS\Release\ModuleProbe;

use Filament\Actions\Action;
use Illuminate\Support\Facades\Gate;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;

final class PickupModule extends ModuleDefinition implements SchemaSetProvider, WithSchema
{
    use OwnsSchema;

    public const string READ = 'pickup.read';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make('studio/pickup')->title('Pickup')->tablePrefix($this->tablePrefix());
    }

    public function tablePrefix(): string
    {
        return 'pku';
    }

    public function schemaSetProviders(): array
    {
        return [self::class];
    }

    public function sets(): array
    {
        return [new SchemaSet('studio/pickup', 'tenant', SchemaScope::Tenant,
            __DIR__.'/migrations', 1, lifecycle: SchemaLifecycle::Module)];
    }

    public function inspect(): Action
    {
        return Action::make('inspectPickup')->authorize(self::READ)->action($this->read(...));
    }

    /**
     * @return array{module: string, schema: string}
     */
    public function read(): array
    {
        Gate::authorize(self::READ);

        return ['module' => $this->manifest()->composerName, 'schema' => $this->sets()[0]->id()];
    }
}
