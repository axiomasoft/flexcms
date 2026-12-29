<?php

declare(strict_types=1);

namespace FlexCMS\Content;

use FlexCMS\Content\Filament\ContentPanelContribution;
use FlexCMS\Content\Internal\SchemaSets;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Composition\WithPanels;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class ContentModule extends ModuleDefinition implements WithPanels, WithSchema
{
    use OwnsSchema;

    public const string PACKAGE = 'flexcms/content';

    public const string PREFIX = 'cms';

    public const string SET_ID = 'flexcms/content:tenant';

    public const string NODE_ENTITY = 'cms.node';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::PACKAGE)
            ->title('Содержимое страниц')
            ->description('Документы, черновики, неизменяемые редакции, Blueprints, ссылки и авторизованное превью')
            ->tablePrefix($this->tablePrefix())
            ->components([]);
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
        return [ContentPanelContribution::class];
    }
}
