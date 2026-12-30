<?php

declare(strict_types=1);

namespace FlexCMS\Media;

use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;

final readonly class MediaSchemaSets implements SchemaSetProvider
{
    public const string PACKAGE = 'flexcms/media';

    public const string TENANT_SET_ID = 'flexcms/media:tenant';

    public function __construct(
        private ?string $root = null,
    ) {}

    /** @return list<SchemaSet> */
    public function sets(): array
    {
        $root = $this->root ?? dirname(__DIR__);

        return [
            new SchemaSet(
                package: self::PACKAGE,
                name: 'tenant',
                scope: SchemaScope::Tenant,
                path: $root.'/database/migrations',
                version: 1,
                drivers: ['pgsql'],
                lifecycle: SchemaLifecycle::Module,
                prerequisiteSets: [
                    'axiomasoft/packman-modules:tenant',
                    'flexcms/dam:tenant',
                ],
            ),
        ];
    }
}
