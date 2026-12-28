<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;

final readonly class DeliverySchemaSets implements SchemaSetProvider
{
    public const string PACKAGE = 'flexcms/delivery';

    public const string CONTROL_SET_ID = 'flexcms/delivery:scope-control';

    public const string TENANT_SET_ID = 'flexcms/delivery:tenant';

    public function __construct(
        private ?string $root = null,
    ) {}

    /** @return list<SchemaSet> */
    public function sets(): array
    {
        $root = $this->root ?? dirname(__DIR__, 2);

        return [
            new SchemaSet(
                package: self::PACKAGE,
                name: 'scope-control',
                scope: SchemaScope::Dedicated,
                path: $root.'/database/migrations/control',
                version: 1,
                drivers: ['pgsql'],
                lifecycle: SchemaLifecycle::Platform,
                connection: 'control',
            ),
            new SchemaSet(
                package: self::PACKAGE,
                name: 'tenant',
                scope: SchemaScope::Tenant,
                path: $root.'/database/migrations/tenant',
                version: 1,
                drivers: ['pgsql'],
                lifecycle: SchemaLifecycle::Platform,
            ),
        ];
    }
}
