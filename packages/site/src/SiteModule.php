<?php

declare(strict_types=1);

namespace Flex\Site;

use Flex\Foundation\Modules\Contracts\WithPanelContributions;
use Flex\Site\Filament\SitePanelContribution;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class SiteModule extends ModuleDefinition implements WithPanelContributions, WithSchema
{
    use OwnsSchema;

    public const string NAME = 'flexcms/site';

    public const string TABLE_PREFIX = 'sit';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::NAME)
            ->title('Site')
            ->tablePrefix($this->tablePrefix());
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
    public function panelContributions(): array
    {
        return [SitePanelContribution::class];
    }
}
