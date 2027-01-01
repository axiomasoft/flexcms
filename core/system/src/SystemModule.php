<?php

declare(strict_types=1);

namespace Flex\System;

use Flex\Foundation\Modules\Contracts\WithPanelContributions;
use Flex\System\Filament\SystemPanelContribution;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class SystemModule extends ModuleDefinition implements WithPanelContributions, WithSchema
{
    use OwnsSchema;

    public const string NAME = 'flexcms/system';

    public const string TABLE_PREFIX = 'sys';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::NAME)
            ->title('System & Recovery')
            ->description('Release lifecycle, write barrier, independent control cluster, PITR recovery, and diagnostics')
            ->tablePrefix($this->tablePrefix());
    }

    public function tablePrefix(): string
    {
        return self::TABLE_PREFIX;
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [SystemSchemaSets::class];
    }

    /** @return list<class-string> */
    public function panelContributions(): array
    {
        return [SystemPanelContribution::class];
    }
}
