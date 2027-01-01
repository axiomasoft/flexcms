<?php

declare(strict_types=1);

namespace Flex\Seo;

use Flex\Foundation\Modules\Contracts\WithOperations;
use Flex\Foundation\Modules\Contracts\WithPanelContributions;
use Flex\Foundation\Modules\Contracts\WithPermissions;
use Flex\Seo\Admin\SeoPanelContribution;
use Flex\Seo\Operations\ManageSeoRedirectOperation;
use Flex\Seo\Operations\UpdateSeoMetaOperation;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class SeoModule extends ModuleDefinition implements WithOperations, WithPanelContributions, WithPermissions, WithSchema
{
    use OwnsSchema;

    public const string PACKAGE = 'flexcms/seo';

    public const string PREFIX = 'seo';

    public const string SET_ID = 'flexcms/seo:tenant';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::PACKAGE)
            ->title('SEO')
            ->description('Built-in SEO metadata, SERP settings, and redirect delegation module')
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
        return [SeoSchemaSets::class];
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return [
            'seo.settings.manage',
            'seo.meta.edit',
        ];
    }

    /** @return list<class-string> */
    public function operations(): array
    {
        return [
            UpdateSeoMetaOperation::class,
            ManageSeoRedirectOperation::class,
        ];
    }

    /** @return list<class-string> */
    public function panelContributions(): array
    {
        return [
            SeoPanelContribution::class,
        ];
    }
}
