<?php

declare(strict_types=1);

namespace Flex\Publication;

use Flex\Foundation\Modules\Contracts\WithEvents;
use Flex\Foundation\Modules\Contracts\WithOperations;
use Flex\Foundation\Modules\Contracts\WithPanelContributions;
use Flex\Foundation\Modules\Contracts\WithPermissions;
use Flex\Publication\Events\IndexPublishedPagesConsumer;
use Flex\Publication\Events\PublicationReleased;
use Flex\Publication\Events\WarmPublishedPage;
use Flex\Publication\Filament\PublicationPanelContribution;
use Flex\Publication\Internal\SchemaSets;
use Flex\Publication\Operations\AuditSeoOperation;
use Flex\Publication\Operations\InspectBlockCatalogOperation;
use Flex\Publication\Operations\InspectReleaseImpactOperation;
use Flex\Publication\Operations\InspectSiteOperation;
use Flex\Publication\Operations\PublishReleaseToolOperation;
use Flex\Publication\Operations\RequestReleaseApprovalOperation;
use Flex\Publication\Operations\ScheduleReleaseOperation;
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

    /** @return list<class-string> */
    public function operations(): array
    {
        return [
            InspectBlockCatalogOperation::class,
            InspectSiteOperation::class,
            InspectReleaseImpactOperation::class,
            AuditSeoOperation::class,
            UpsertRedirectOperation::class,
            RequestReleaseApprovalOperation::class,
            PublishReleaseToolOperation::class,
            ScheduleReleaseOperation::class,
        ];
    }

    public function events(): array
    {
        return [
            'publishes' => [PublicationReleased::class],
            'consumers' => [
                WarmPublishedPage::CONSUMER_NAME => WarmPublishedPage::class,
                IndexPublishedPagesConsumer::CONSUMER_NAME => IndexPublishedPagesConsumer::class,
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
