<?php

declare(strict_types=1);

namespace Flex\Content;

use Flex\Access\Contracts\AccessChecker;
use Flex\Content\Adapters\ContentDocumentPlacementAdapter;
use Flex\Content\Blueprints\BlueprintRegistry;
use Flex\Content\Blueprints\BlueprintRepository;
use Flex\Content\Blueprints\BlueprintTypeGenerator;
use Flex\Content\Blueprints\Compiler\CompileType;
use Flex\Content\Blueprints\Compiler\ProposalImporter;
use Flex\Content\Config\PreviewConfigSection;
use Flex\Content\Console\ContentTypesGenerateCommand;
use Flex\Content\Console\ImportBlueprintProposalCommand;
use Flex\Content\Console\MakeBlockCommand;
use Flex\Content\Console\MakeBlueprintCommand;
use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Contracts\SaveTransportHook;
use Flex\Content\Data\PreviewOptions;
use Flex\Content\Documents\CollectReferences;
use Flex\Content\Documents\DocumentManager;
use Flex\Content\Documents\ValidateDocument;
use Flex\Content\Editing\ImpactPreview;
use Flex\Content\Editing\MediaPickerController;
use Flex\Content\Editing\NoopPrepareImages;
use Flex\Content\Editing\NoopSaveTransportHook;
use Flex\Content\Editing\PageDraftMapper;
use Flex\Content\Editing\PageMetadataInput;
use Flex\Content\Editing\PrepareImages;
use Flex\Content\Editing\ResolveField;
use Flex\Content\Filament\BlockInspector;
use Flex\Content\Filament\EditPage;
use Flex\Content\Http\ContentRoutes;
use Flex\Content\Internal\ContentAuthorizer;
use Flex\Content\Internal\DocumentRows;
use Flex\Content\Operations\SavePageSeoOperation;
use Flex\Content\Preview\BlockPreviewRegistry;
use Flex\Content\Preview\IssuePreview;
use Flex\Content\Preview\PreviewTicketStore;
use Flex\Content\Preview\ResolveSelection;
use Flex\Extensions\Contracts\DocumentPlacementPort;
use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Kernel\Runtime\WorkerStateRegistry;
use Flex\Panels\Laravel\PanelContributions;
use Flex\Render\Data\BlockRegistry;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Factory;
use Livewire\Livewire;
use Packman\Schema\Laravel\SchemaExtensions;

/**
 * Registers CMS Content SchemaSetProvider, views, Livewire editor component, HTTP routes, and services.
 * Never loads migrations implicitly via loadMigrationsFrom(), never runs DDL in web requests,
 * and never imports Storefront or Publication from its constructor/register().
 */
final class ContentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Configuration::register($this->app, new PreviewConfigSection);
        SchemaExtensions::registerProviders($this->app, ...(new ContentModule)->schemaSetProviders());

        PanelContributions::register($this->app, ContentModule::class);

        $this->app->bindIf(PrepareImages::class, NoopPrepareImages::class);
        $this->app->singleton(DocumentPlacementPort::class, ContentDocumentPlacementAdapter::class);

        $this->app->singleton(ResolveField::class);
        $this->app->singleton(PageMetadataInput::class);
        $this->app->singleton(CollectReferences::class);
        $this->app->scoped(ContentAuthorizer::class);
        $this->app->singleton(SaveTransportHook::class, NoopSaveTransportHook::class);
        $this->app->singleton(BlockPreviewRegistry::class);
        $this->app->singleton(ImpactPreview::class);
        $this->app->scoped(DocumentRows::class);
        $this->app->bind(DocumentRepository::class, static fn (Application $app): DocumentRepository => $app->make(DocumentRows::class));
        $this->app->singleton(PreviewTicketStore::class, static function (Application $app): PreviewTicketStore {
            $cache = $app->make(CacheManager::class);
            $options = $app->make(PreviewOptions::class);

            return new PreviewTicketStore(cache: $cache->store($options->store($cache->getDefaultDriver())));
        });
        $this->app->afterResolving(PreviewTicketStore::class, static function (PreviewTicketStore $store, Application $app): void {
            if ($app->bound(WorkerStateRegistry::class)) {
                $app->make(WorkerStateRegistry::class)->register($store);
            }
        });

        $this->app->bind(ValidateDocument::class);
        $this->app->bind(PageDraftMapper::class);
        $this->app->bind(SaveDraft::class);
        $this->app->bind(IssuePreview::class, static fn (Application $app): IssuePreview => new IssuePreview(
            $app->make(DocumentRows::class),
            $app->make(BlockRegistry::class),
            $app->make(PreviewTicketStore::class),
            authorizer: $app->make(ContentAuthorizer::class),
            resolveField: $app->make(ResolveField::class),
            previewRegistry: $app->make(BlockPreviewRegistry::class),
        ));
        $this->app->bind(ResolveSelection::class);

        $this->app->singleton(CompileType::class, static fn (): CompileType => new CompileType);
        $this->app->singleton(ProposalImporter::class);
        $this->app->singleton(BlueprintTypeGenerator::class, static fn (): BlueprintTypeGenerator => new BlueprintTypeGenerator);
        $this->app->singleton(BlueprintRegistry::class, static function (Application $app): BlueprintRegistry {
            $registry = new BlueprintRegistry;
            if (function_exists('base_path')) {
                $registry->discoverFromDirectory(base_path('studio/content-types'));
            }

            return $registry;
        });
        $this->app->scoped(BlueprintRepository::class);
        $this->app->scoped(DocumentManager::class);

        $this->app->bind(MediaPickerController::class);
        $this->app->scoped(SavePageSeoOperation::class, static fn (Application $app): SavePageSeoOperation => new SavePageSeoOperation(
            connection: $app->make(ConnectionInterface::class),
            saveDraft: SaveDraft::forConnection(
                $app->make(ConnectionInterface::class),
                $app->make(AccessChecker::class),
            ),
        ));
    }

    public function boot(): void
    {
        if ($this->app->bound('view')) {
            /** @var Factory $view */
            $view = $this->app->make('view');
            $view->addNamespace('content', __DIR__.'/../resources/views');
        }
        if (class_exists(Livewire::class) && $this->app->bound('livewire')) {
            Livewire::component('content.edit-page', EditPage::class);
            Livewire::component(BlockInspector::ALIAS, BlockInspector::class);
        }
        if ($this->app->bound('router')) {
            /** @var Router $router */
            $router = $this->app->make('router');
            ContentRoutes::register($router);
        }
        if ($this->app->runningInConsole()) {
            $this->commands([
                MakeBlueprintCommand::class,
                ImportBlueprintProposalCommand::class,
                MakeBlockCommand::class,
                ContentTypesGenerateCommand::class,
            ]);
        }
    }
}
