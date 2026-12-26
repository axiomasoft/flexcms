<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

use Composer\InstalledVersions;
use FlexCMS\Sites\Contracts\ModulePermissionContributor;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Entities\Entity;
use Packman\Modules\Data\Extenders\Permissions;
use Packman\Modules\Data\Lifecycle\ModuleManifest;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;

final class SitesModule extends ModuleDefinition implements SchemaSetProvider, WithSchema
{
    use OwnsSchema;

    public const string NAME = 'flexcms/sites';

    public const string NODE = 'sit.node';

    public const array CORE_RIGHTS = ['read', 'field.title.read', 'write', 'field.title.write', 'preview', 'panel', 'publish'];

    public const array RIGHTS = self::CORE_RIGHTS;

    /** @return list<string> */
    public static function rights(): array
    {
        $rights = self::CORE_RIGHTS;
        if (function_exists('app')) {
            try {
                foreach (app()->tagged(ModulePermissionContributor::class) as $contributor) {
                    if ($contributor instanceof ModulePermissionContributor) {
                        foreach ($contributor->modulePermissions() as $permission) {
                            if (is_string($permission) && $permission !== '' && ! in_array($permission, $rights, true)) {
                                $rights[] = $permission;
                            }
                        }
                    }
                }
            } catch (\Throwable) {
                // Keep core rights available during early offline compilation.
            }
        }

        return $rights;
    }

    public static function owner(): string
    {
        return InstalledVersions::getRootPackage()['name'];
    }

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::owner())->title('Sites')->tablePrefix($this->tablePrefix())->extends([
            Entity::make(Node::class)->handle(self::NODE)->table('sit_nodes')->titleAttribute('title'),
            Permissions::group(self::NODE, self::rights())->scopeable(),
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
