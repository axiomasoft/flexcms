<?php

declare(strict_types=1);

namespace FlexCMS\Chat;

use Composer\InstalledVersions;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;

final class SchemaSets implements SchemaSetProvider
{
    public const string SET_ID = 'flexcms/chat:tenant';

    public const int VERSION = 1;

    public function __construct(
        private readonly ?bool $siteInstalled = null,
    ) {}

    /** @return list<SchemaSet> */
    public function sets(): array
    {
        $hasSite = $this->siteInstalled
            ?? (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('flexcms/site'));
        $prerequisites = $hasSite ? ['flexcms/site:tenant'] : [];

        return [
            new SchemaSet(
                package: ChatModule::NAME,
                name: 'tenant',
                scope: SchemaScope::Tenant,
                path: __DIR__.'/../database/migrations',
                version: self::VERSION,
                drivers: ['pgsql'],
                lifecycle: SchemaLifecycle::Module,
                prerequisiteSets: $prerequisites,
            ),
        ];
    }
}
