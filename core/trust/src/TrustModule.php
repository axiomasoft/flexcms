<?php

declare(strict_types=1);

namespace FlexCMS\Trust;

use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class TrustModule extends ModuleDefinition implements WithSchema
{
    use OwnsSchema;

    public const string NAME = 'flexcms/trust';

    public const string TABLE_PREFIX = 'trs';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::NAME)
            ->title('Trust & Verification')
            ->description('Ed25519 release/receipt verification, trust roots rotation, and sequence guards')
            ->tablePrefix($this->tablePrefix());
    }

    public function tablePrefix(): string
    {
        return self::TABLE_PREFIX;
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [TrustSchemaSets::class];
    }
}
