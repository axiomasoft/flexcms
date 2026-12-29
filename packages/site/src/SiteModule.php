<?php

declare(strict_types=1);

namespace FlexCMS\Site;

use FlexCMS\Site\Filament\SitePanelContribution;
use FlexCMS\Site\Models\Site;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Composition\WithPanels;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Entities\Entity;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class SiteModule extends ModuleDefinition implements WithPanels, WithSchema
{
    use OwnsSchema;

    public const string NAME = 'flexcms/site';

    public const string TABLE_PREFIX = 'site';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::NAME)
            ->title('Site')
            ->tablePrefix($this->tablePrefix())
            ->extends([
                Entity::make(Site::class)->handle('site.site')->table('site_sites')->titleAttribute('title'),
            ]);
    }

    public function tablePrefix(): string
    {
        return self::TABLE_PREFIX;
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [SiteSchemaSets::class];
    }

    /** @return list<class-string> */
    public function panelProviders(): array
    {
        return [SitePanelContribution::class];
    }
}
