<?php

declare(strict_types=1);

namespace Flex\Dam;

use Flex\Dam\Internal\MediaSchemaSets;
use Flex\Foundation\Modules\Contracts\WithPermissions;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class MediaModule extends ModuleDefinition implements WithPermissions, WithSchema
{
    use OwnsSchema;

    #[Override]
    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make('flexcms/dam')
            ->title('Media')
            ->description('Tenant-scoped private media lifecycle primitives.')
            ->tablePrefix($this->tablePrefix());
    }

    public function tablePrefix(): string
    {
        return 'med';
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return [
            'media.asset.read',
            'media.asset.upload_svg',
            'media.asset.revoke',
        ];
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [MediaSchemaSets::class];
    }
}
