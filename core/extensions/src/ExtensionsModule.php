<?php

declare(strict_types=1);

namespace Flex\Extensions;

use Flex\Extensions\Blocks\Notice\Definition as NoticeDefinition;
use Flex\Extensions\Diagnostics\ExtensionsHealthCheck;
use Flex\Extensions\Filament\ExtensionsPanelContribution;
use Flex\Foundation\Modules\Contracts\WithBlocks;
use Flex\Foundation\Modules\Contracts\WithPanelContributions;
use Flex\Foundation\Modules\Contracts\WithPermissions;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Extensions\Contracts\Runtime\WithDiagnostics;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class ExtensionsModule extends ModuleDefinition implements WithBlocks, WithDiagnostics, WithPanelContributions, WithPermissions, WithSchema
{
    use OwnsSchema;

    public const string PACKAGE = 'flexcms/extensions';

    public const string PREFIX = 'ext';

    public const string SET_ID = 'flexcms/extensions:tenant';

    public const string ENTITY_KEY = 'ext.extension';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::PACKAGE)
            ->title('Дополнения')
            ->description('Подписанные пакеты данных, lease CAS и декларативный блок уведомлений')
            ->tablePrefix($this->tablePrefix())
            ->components([NoticeDefinition::class]);
    }

    public function tablePrefix(): string
    {
        return self::PREFIX;
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [SchemaSets::class];
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return [
            'extensions.read',
            'extensions.install',
            'extensions.enable',
            'extensions.disable',
        ];
    }

    /** @return list<class-string> */
    public function panelContributions(): array
    {
        return [
            ExtensionsPanelContribution::class,
        ];
    }

    /** @return list<class-string> */
    public function healthChecks(): array
    {
        return [
            ExtensionsHealthCheck::class,
        ];
    }

    /** @return list<class-string> */
    public function problemProviders(): array
    {
        return [];
    }

    /** @return list<array{key: string, definition: class-string, variants: list<string>}> */
    public function blocks(): array
    {
        return [
            [
                'key' => 'extension.notice',
                'definition' => NoticeDefinition::class,
                'variants' => ['default'],
            ],
        ];
    }
}
