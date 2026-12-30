<?php

declare(strict_types=1);

namespace FlexCMS\Setup;

use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class SetupModule extends ModuleDefinition implements WithSchema
{
    use OwnsSchema;

    public const string NAME = 'flexcms/setup';

    public const string TABLE_PREFIX = 'stp';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::NAME)
            ->title('Installation & Setup')
            ->description('Stage-2 installation orchestration, schema application, and live probe verification')
            ->tablePrefix($this->tablePrefix());
    }

    public function tablePrefix(): string
    {
        return self::TABLE_PREFIX;
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [SetupSchemaSets::class];
    }
}
