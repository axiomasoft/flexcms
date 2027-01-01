<?php

declare(strict_types=1);

namespace Flex\Content;

use Flex\Content\Filament\ContentPanelContribution;
use Flex\Content\Internal\SchemaSets;
use Flex\Content\Operations\CreatePageDraftOperation;
use Flex\Content\Operations\GetPageOperation;
use Flex\Content\Operations\InspectBlueprintsOperation;
use Flex\Content\Operations\ListPagesOperation;
use Flex\Content\Operations\SavePageDraftOperation;
use Flex\Content\Operations\SavePageSeoOperation;
use Flex\Foundation\Modules\Contracts\WithOperations;
use Flex\Foundation\Modules\Contracts\WithPanelContributions;
use Flex\Foundation\Modules\Contracts\WithPermissions;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class ContentModule extends ModuleDefinition implements WithOperations, WithPanelContributions, WithPermissions, WithSchema
{
    use OwnsSchema;

    public const string NAME = 'flexcms/content';

    public const string TABLE_PREFIX = 'cms';

    public const string PACKAGE = self::NAME;

    public const string PREFIX = self::TABLE_PREFIX;

    public const string SET_ID = 'flexcms/content:tenant';

    public const string NODE_ENTITY = 'cms.node';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::NAME)
            ->title('Content & Blueprints')
            ->description('Documents, drafts, immutable revisions, code-first Blueprints, references, and authorized previews')
            ->tablePrefix($this->tablePrefix())
            ->components([]);
    }

    public function tablePrefix(): string
    {
        return self::PREFIX;
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return [
            'cms.document.read',
            'cms.document.write',
            'cms.document.preview',
            'cms.document.publish',
            'cms.document.panel',
        ];
    }

    /** @return list<array{operationId: string, handler: class-string, mcpExposure: bool}> */
    public function operations(): array
    {
        return [
            ['operationId' => InspectBlueprintsOperation::OPERATION_ID, 'handler' => InspectBlueprintsOperation::class, 'mcpExposure' => true],
            ['operationId' => ListPagesOperation::OPERATION_ID, 'handler' => ListPagesOperation::class, 'mcpExposure' => true],
            ['operationId' => GetPageOperation::OPERATION_ID, 'handler' => GetPageOperation::class, 'mcpExposure' => true],
            ['operationId' => CreatePageDraftOperation::OPERATION_ID, 'handler' => CreatePageDraftOperation::class, 'mcpExposure' => true],
            ['operationId' => SavePageDraftOperation::OPERATION_ID, 'handler' => SavePageDraftOperation::class, 'mcpExposure' => true],
            ['operationId' => SavePageSeoOperation::OPERATION_ID, 'handler' => SavePageSeoOperation::class, 'mcpExposure' => false],
        ];
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [SchemaSets::class];
    }

    /** @return list<class-string> */
    public function panelContributions(): array
    {
        return [ContentPanelContribution::class];
    }
}
