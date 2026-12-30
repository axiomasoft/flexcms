<?php

declare(strict_types=1);

namespace FlexCMS\Seo;

use FlexCMS\Access\Contracts\AccessChecker;
use FlexCMS\AdminKit\Assets\AdminAssetRegistry;
use FlexCMS\AdminKit\Events\EntityDeleted;
use FlexCMS\Content\Operations\SavePageSeoOperation;
use FlexCMS\Panels\Registries\SettingsSchemaRegistry;
use FlexCMS\Panels\Registry\PanelContributionRegistry;
use FlexCMS\Publication\Operations\UpsertRedirectOperation;
use FlexCMS\Seo\Admin\SeoMetaTabSlot;
use FlexCMS\Seo\Admin\SeoPanelContribution;
use FlexCMS\Seo\Operations\ManageSeoRedirectOperation;
use FlexCMS\Seo\Operations\UpdateSeoMetaOperation;
use FlexCMS\Seo\Repositories\SeoMetaRepository;
use FlexCMS\Seo\Settings\SeoSettingsDto;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Schema\Laravel\SchemaExtensions;

final class SeoServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        SchemaExtensions::registerProviders($this->app, SeoSchemaSets::class);

        $this->app->scoped(SeoMetaRepository::class, static fn (Application $app): SeoMetaRepository => new SeoMetaRepository(
            connection: $app->make(DatabaseManager::class)->connection(),
        ));

        $this->app->scoped(UpdateSeoMetaOperation::class, static fn (Application $app): UpdateSeoMetaOperation => new UpdateSeoMetaOperation(
            repository: $app->make(SeoMetaRepository::class),
            savePageSeo: $app->bound(SavePageSeoOperation::class) ? $app->make(SavePageSeoOperation::class) : null,
            accessChecker: $app->bound(AccessChecker::class) ? $app->make(AccessChecker::class) : null,
        ));

        $this->app->scoped(ManageSeoRedirectOperation::class, static fn (Application $app): ManageSeoRedirectOperation => new ManageSeoRedirectOperation(
            upsertRedirect: $app->make(UpsertRedirectOperation::class),
        ));

        $this->app->scoped(SeoMetaTabSlot::class, static fn (Application $app): SeoMetaTabSlot => new SeoMetaTabSlot(
            repository: $app->make(SeoMetaRepository::class),
            updateOperation: $app->make(UpdateSeoMetaOperation::class),
            savePageSeo: $app->bound(SavePageSeoOperation::class) ? $app->make(SavePageSeoOperation::class) : null,
        ));

        if (class_exists(PanelContributionRegistry::class)) {
            $this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry): void {
                $registry->register(SeoPanelContribution::contribution());
            });
        }

        if (class_exists(SettingsSchemaRegistry::class)) {
            $this->app->afterResolving(SettingsSchemaRegistry::class, static function (SettingsSchemaRegistry $registry): void {
                $registry->registerDto(SeoSettingsDto::NAMESPACE, SeoSettingsDto::class);
            });
        }

        if (class_exists(AdminAssetRegistry::class)) {
            $this->app->afterResolving(AdminAssetRegistry::class, static function (AdminAssetRegistry $registry): void {
                $registry->registerProvider(new SeoPanelContribution, dirname(__DIR__));
            });
        }
    }

    public function boot(): void
    {
        if ($this->app->bound('view')) {
            $this->loadViewsFrom(__DIR__.'/../resources/views', 'seo');
        }

        if ($this->app->bound('translator')) {
            $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'seo');
        }

        if ($this->app->bound(Dispatcher::class) && class_exists(EntityDeleted::class)) {
            $this->app->make(Dispatcher::class)->listen(
                EntityDeleted::class,
                function (EntityDeleted $event): void {
                    if ($event->entityType === 'content.document') {
                        return;
                    }
                    $this->app->make(SeoMetaRepository::class)->deleteForEntity(
                        ctx: $event->executionContext,
                        entityType: $event->entityType,
                        entityId: $event->entityId,
                        locale: $event->locale,
                    );
                },
            );
        }
    }
}
