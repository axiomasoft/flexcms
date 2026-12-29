<?php

declare(strict_types=1);

namespace FlexCMS\Blocks;

use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class BlocksModule extends ModuleDefinition
{
    public const string PACKAGE = 'flexcms/blocks';

    /** @var list<class-string> */
    public const array COMPONENTS = [
        Breadcrumbs\Definition::class,
        CtaBanner\Definition::class,
        Divider\Definition::class,
        FaqAccordion\Definition::class,
        FeatureGrid\Definition::class,
        Gallery\Definition::class,
        Group\Definition::class,
        Heading\Definition::class,
        Hero\Definition::class,
        Image\Definition::class,
        Link\Definition::class,
        RichText\Definition::class,
        Stats\Definition::class,
        Testimonial\Definition::class,
        Text\Definition::class,
        TextMedia\Definition::class,
    ];

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::PACKAGE)
            ->title('Базовые блоки')
            ->description('16 базовых контентных блоков без зависимостей от публикации, магазина и чата')
            ->components(self::COMPONENTS);
    }
}
