<?php

declare(strict_types=1);

namespace Flex\Media;

use Flex\Foundation\Modules\Contracts\WithPanelContributions;
use Flex\Media\Filament\MediaPanelContribution;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class MediaModule extends ModuleDefinition implements WithPanelContributions, WithSchema
{
    use OwnsSchema;

    public const string PACKAGE = 'flexcms/media';

    public const string SET_ID = 'flexcms/media:tenant';

    public const string TABLE_PREFIX = 'cme';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::PACKAGE)
            ->title('Media Library')
            ->description('Unified DAM web delivery, placements, presets, and Filament media library.')
            ->tablePrefix($this->tablePrefix());
    }

    public function tablePrefix(): string
    {
        return self::TABLE_PREFIX;
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [MediaSchemaSets::class];
    }

    /** @return list<class-string> */
    public function panelContributions(): array
    {
        return [MediaPanelContribution::class];
    }
}
