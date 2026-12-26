<?php

declare(strict_types=1);

namespace FlexCMS\Forms;

use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class FormsModule extends ModuleDefinition implements WithSchema
{
    use OwnsSchema;

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make('flexcms/forms')->title('Обратная связь')->tablePrefix('frm')
            ->components([Blocks\Contact\Definition::class]);
    }

    public function tablePrefix(): string
    {
        return 'frm';
    }

    public function schemaSetProviders(): array
    {
        return [SchemaSets::class];
    }
}
