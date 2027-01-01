<?php

declare(strict_types=1);

namespace Flex\Publication;

use Flex\Foundation\Modules\Contracts\WithEvents;
use Flex\Foundation\Modules\Contracts\WithOperations;
use Flex\Foundation\Modules\Contracts\WithPanelContributions;
use Flex\Foundation\Modules\Contracts\WithPermissions;
use Flex\Publication\Events\IndexPublishedPagesConsumer;
use Flex\Publication\Events\PublicationReleased;
use Flex\Publication\Events\WarmPublishedPageConsumer;
use Flex\Publication\Filament\PublicationPanelContribution;
use Flex\Publication\Internal\SchemaSets;
use Flex\Publication\Operations\AuditSeoOperation;
use Flex\Publication\Operations\InspectBlockCatalogOperation;
use Flex\Publication\Operations\InspectReleaseImpactOperation;
use Flex\Publication\Operations\InspectSiteOperation;
use Flex\Publication\Operations\PublishReleaseToolOperation;
use Flex\Publication\Operations\RequestReleaseApprovalOperation;
use Flex\Publication\Operations\UpsertRedirectOperation;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class PublicationModule extends ModuleDefinition implements WithEvents, WithOperations, WithPanelContributions, WithPermissions, WithSchema
{
    use OwnsSchema;

    public const string NAME = 'flexcms/publication';

    public const string TABLE_PREFIX = 'pub';

    public const string PACKAGE = self::NAME;

    public const string PREFIX = self::TABLE_PREFIX;

    public const string SET_ID = 'flexcms/publication:tenant';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::NAME)
            ->title('Publication & Releases')
            ->description('Atomic Draft-Revision-Release publishing, canonical SEO routes, redirects, and instant rollback')
            ->tablePrefix($this->tablePrefix());
    }

    public function tablePrefix(): string
    {
        return self::PREFIX;
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return [
            'cms.publication.publish',
            'cms.publication.disable',
            'cms.publication.extensions_disable',
        ];
    }

    /** @return list<array{operationId: string, handler: class-string, mcpExposure: bool}> */
    public function operations(): array
    {
        return [
            ['operationId' => InspectBlockCatalogOperation::OPERATION_ID, 'handler' => InspectBlockCatalogOperation::class, 'mcpExposure' => true],
            ['operationId' => InspectSiteOperation::OPERATION_ID, 'handler' => InspectSiteOperation::class, 'mcpExposure' => true],
            ['operationId' => InspectReleaseImpactOperation::OPERATION_ID, 'handler' => InspectReleaseImpactOperation::class, 'mcpExposure' => true],
            ['operationId' => AuditSeoOperation::OPERATION_ID, 'handler' => AuditSeoOperation::class, 'mcpExposure' => true],
            ['operationId' => UpsertRedirectOperation::OPERATION_ID, 'handler' => UpsertRedirectOperation::class, 'mcpExposure' => true],
            ['operationId' => RequestReleaseApprovalOperation::OPERATION_ID, 'handler' => RequestReleaseApprovalOperation::class, 'mcpExposure' => true],
            ['operationId' => PublishReleaseToolOperation::OPERATION_ID, 'handler' => PublishReleaseToolOperation::class, 'mcpExposure' => true],
        ];
    }

    /**
     * @return array{
     *     publishes: list<string>,
     *     consumers: list<array{event: string, version: int, handler: class-string, consumer: string}>,
     * }
     */
    public function events(): array
    {
        return [
            'publishes' => ['publication.released.v1'],
            'consumers' => [
                [
                    'event' => PublicationReleased::CONTRACT_NAME,
                    'version' => PublicationReleased::CONTRACT_VERSION,
                    'handler' => WarmPublishedPageConsumer::class,
                    'consumer' => WarmPublishedPageConsumer::CONSUMER_NAME,
                ],
                [
                    'event' => PublicationReleased::CONTRACT_NAME,
                    'version' => PublicationReleased::CONTRACT_VERSION,
                    'handler' => IndexPublishedPagesConsumer::class,
                    'consumer' => IndexPublishedPagesConsumer::CONSUMER_NAME,
                ],
            ],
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
        return [PublicationPanelContribution::class];
    }
}
