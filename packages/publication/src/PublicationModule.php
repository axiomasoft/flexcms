<?php

declare(strict_types=1);

namespace FlexCMS\Publication;

use FlexCMS\Publication\Filament\PublicationPanelContribution;
use FlexCMS\Publication\Internal\SchemaSets;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Composition\WithPanels;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class PublicationModule extends ModuleDefinition implements WithPanels, WithSchema
{
    use OwnsSchema;

    public const string PACKAGE = 'flexcms/publication';

    public const string PREFIX = 'pub';

    public const string SET_ID = 'flexcms/publication:tenant';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::PACKAGE)
            ->title('Публикация поколений')
            ->description('Подготовка, подтверждение, маршруты SEO, единая голова и возврат через новое поколение')
            ->tablePrefix($this->tablePrefix());
    }

    public function tablePrefix(): string
    {
        return self::PREFIX;
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [SchemaSets::class];
    }

    /** @return list<class-string> */
    public function panelProviders(): array
    {
        return [PublicationPanelContribution::class];
    }
}
