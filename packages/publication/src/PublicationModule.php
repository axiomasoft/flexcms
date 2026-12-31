<?php

declare(strict_types=1);

namespace Flex\Publication;

use Flex\Foundation\Modules\Contracts\WithPermissions;
use Flex\Publication\Filament\PublicationPanelContribution;
use Flex\Publication\Internal\SchemaSets;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Composition\WithPanels;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class PublicationModule extends ModuleDefinition implements WithPanels, WithPermissions, WithSchema
{
    use OwnsSchema;

    public const string NAME = 'flexcms/publication';

    public const string TABLE_PREFIX = 'pub';

    public const string PACKAGE = self::NAME;

    public const string PREFIX = self::TABLE_PREFIX;

    public const string SET_ID = 'flexcms/publication:tenant';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::NAME)
            ->title('Publication & Releases')
            ->description('Atomic Draft-Revision-Release publishing, canonical SEO routes, redirects, and instant rollback')
            ->tablePrefix($this->tablePrefix());
    }

    public function tablePrefix(): string
    {
        return self::PREFIX;
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return [
            'cms.publication.publish',
            'cms.publication.disable',
            'cms.publication.extensions_disable',
        ];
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
