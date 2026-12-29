<?php

declare(strict_types=1);

namespace FlexCMS\Content;

use FlexCMS\Content\Blocks\TextMedia\Definition as TextMediaDefinition;
use FlexCMS\Content\Internal\SchemaSets;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class ContentModule extends ModuleDefinition implements WithSchema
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
            ->description('Документы, черновики, неизменяемые редакции, ссылки и авторизованное превью')
            ->tablePrefix($this->tablePrefix())
            ->components([
                TextMediaDefinition::class,
                Blocks\Group\Definition::class,
                Blocks\Heading\Definition::class,
                Blocks\Text\Definition::class,
                Blocks\Image\Definition::class,
                Blocks\Link\Definition::class,
                Blocks\Hero\Definition::class,
                Blocks\RichText\Definition::class,
                Blocks\FeatureGrid\Definition::class,
                Blocks\CtaBanner\Definition::class,
                Blocks\FaqAccordion\Definition::class,
                Blocks\Testimonial\Definition::class,
                Blocks\Gallery\Definition::class,
                Blocks\Stats\Definition::class,
                Blocks\Divider\Definition::class,
                Blocks\Breadcrumbs\Definition::class,
            ]);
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
}
