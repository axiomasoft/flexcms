<?php

declare(strict_types=1);

namespace Flex\Seo;

use Flex\Access\Contracts\AccessChecker;
use Flex\AdminKit\Assets\AdminAssetRegistry;
use Flex\AdminKit\Events\EntityDeleted;
use Flex\Content\Operations\SavePageSeoOperation;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Panels\Laravel\PanelContributions;
use Flex\Panels\Registries\SettingsFormRegistry;
use Flex\Publication\Operations\UpsertRedirectOperation;
use Flex\Seo\Admin\SeoMetaTabSlot;
use Flex\Seo\Admin\SeoPanelContribution;
use Flex\Seo\Operations\ManageSeoRedirectOperation;
use Flex\Seo\Operations\UpdateSeoMetaOperation;
use Flex\Seo\Repositories\SeoMetaRepository;
use Flex\Seo\Settings\SeoSettingsDto;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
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
            accessChecker: $app->make(AccessChecker::class),
            savePageSeo: $app->bound(SavePageSeoOperation::class) ? $app->make(SavePageSeoOperation::class) : null,
        ));

        $this->app->scoped(ManageSeoRedirectOperation::class, static fn (Application $app): ManageSeoRedirectOperation => new ManageSeoRedirectOperation(
            upsertRedirect: $app->make(UpsertRedirectOperation::class),
        ));

        $this->app->scoped(SeoMetaTabSlot::class, static fn (Application $app): SeoMetaTabSlot => new SeoMetaTabSlot(
            repository: $app->make(SeoMetaRepository::class),
            updateOperation: $app->make(UpdateSeoMetaOperation::class),
            // Slot handlers may be mounted before a user is authenticated. Resolve at write time.
            currentPrincipal: static function () use ($app): ?Principal {
                if ($app->bound(Principal::class)) {
                    return $app->make(Principal::class);
                }
                $user = $app->bound(AuthFactory::class) ? $app->make(AuthFactory::class)->guard()->user() : null;

                return $user instanceof Principal ? $user : null;
            },
            savePageSeo: $app->bound(SavePageSeoOperation::class) ? $app->make(SavePageSeoOperation::class) : null,
        ));

        PanelContributions::register($this->app, SeoModule::class);

        if (class_exists(SettingsFormRegistry::class)) {
            $this->app->afterResolving(SettingsFormRegistry::class, static function (SettingsFormRegistry $registry): void {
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
