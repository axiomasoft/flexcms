<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class MediaPublicationModule extends ModuleDefinition implements WithSchema
{
    use OwnsSchema;

    public const PACKAGE = 'flexcms/media-publication';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::PACKAGE)->title('Публикация изображений')->tablePrefix($this->tablePrefix());
    }

    public function tablePrefix(): string
    {
        return 'mga';
    }

    public function schemaSetProviders(): array
    {
        return [Internal\SchemaSets::class];
    }
}
