<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Entities\Entity;
use Packman\Modules\Data\Extenders\Permissions;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\{SchemaLifecycle, SchemaScope};

final class SitesModule extends ModuleDefinition implements WithSchema, SchemaSetProvider
{
    use OwnsSchema;

    public const string NAME = 'flexcms/sites';
    public const string NODE = 'sit.node';
    public const array RIGHTS = ['read', 'field.title.read', 'write', 'field.title.write', 'preview', 'panel', 'install', 'disable', 'publish', 'orders', 'catalog', 'inbox'];

    public static function owner(): string
    {
        return \Composer\InstalledVersions::getRootPackage()['name'];
    }

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::owner())->title('Sites')->tablePrefix($this->tablePrefix())->extends([
            Entity::make(Node::class)->handle(self::NODE)->table('sit_nodes')->titleAttribute('title'),
            Permissions::group(self::NODE, self::RIGHTS)->scopeable(),
        ]);
    }

    public function tablePrefix(): string
    {
        return 'sit';
    }

    public function schemaSetProviders(): array
    {
        return [self::class];
    }

    public function sets(): array
    {
        return [new SchemaSet(self::NAME, 'tenant', SchemaScope::Tenant, dirname(__DIR__).'/database/migrations',
            1, ['pgsql'], SchemaLifecycle::Module)];
    }
}
