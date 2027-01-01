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
use Flex\Content\Filament\ContentPanelContribution;
use Flex\Content\Filament\EditPage;
use Flex\Content\Http\ContentRoutes;
use Flex\Content\Internal\ContentAuthorizer;
use Flex\Content\Internal\DocumentRows;
use Flex\Content\Operations\CreatePageDraftOperation;
use Flex\Content\Operations\GetPageOperation;
use Flex\Content\Operations\InspectBlueprintsOperation;
use Flex\Content\Operations\ListPagesOperation;
use Flex\Content\Operations\SavePageDraftOperation;
use Flex\Content\Operations\SavePageSeoOperation;
use Flex\Content\Preview\BlockPreviewRegistry;
use Flex\Content\Preview\IssuePreview;
use Flex\Content\Preview\PreviewTicketStore;
use Flex\Content\Preview\ResolveSelection;
use Flex\Dam\Contracts\AssetPicker;
use Flex\Dam\Revocation\RevokeAsset;
use Flex\Extensions\Contracts\DocumentPlacementPort;
use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Kernel\Runtime\WorkerStateRegistry;
use Flex\Panels\Registries\PanelContributionRegistry;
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

        if (class_exists(PanelContributionRegistry::class)) {
            $this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry): void {
                $registry->register(ContentPanelContribution::contribution());
            });
        }

        $this->app->bindIf(PrepareImages::class, NoopPrepareImages::class);
        $this->app->singleton(DocumentPlacementPort::class, ContentDocumentPlacementAdapter::class);

        $this->app->singleton(ResolveField::class);
        $this->app->singleton(PageMetadataInput::class);
        $this->app->singleton(CollectReferences::class);
        $this->app->singleton(ContentAuthorizer::class, static fn (Application $app): ContentAuthorizer => new ContentAuthorizer(
            $app->make(AccessChecker::class),
        ));
        $this->app->singleton(SaveTransportHook::class, NoopSaveTransportHook::class);
        $this->app->singleton(BlockPreviewRegistry::class);
        $this->app->singleton(ImpactPreview::class, static fn (Application $app): ImpactPreview => new ImpactPreview($app->make(ResolveField::class)));
        $this->app->scoped(DocumentRows::class, static fn (): DocumentRows => new DocumentRows);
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

        $this->app->bind(ValidateDocument::class, static fn (Application $app): ValidateDocument => new ValidateDocument(
            $app->make(BlockRegistry::class),
            $app->make(ResolveField::class),
        ));
        $this->app->bind(PageDraftMapper::class, static fn (Application $app): PageDraftMapper => new PageDraftMapper(
            $app->make(BlockRegistry::class),
            $app->make(PageMetadataInput::class),
            $app->make(ResolveField::class),
            previewRegistry: $app->make(BlockPreviewRegistry::class),
        ));
        $this->app->bind(SaveDraft::class, static fn (Application $app): SaveDraft => new SaveDraft(
            rows: $app->make(DocumentRows::class),
            authorizer: $app->make(ContentAuthorizer::class),
            accessChecker: $app->make(AccessChecker::class),
            validateDocument: $app->make(ValidateDocument::class),
            mapper: $app->make(PageDraftMapper::class),
            registry: $app->make(BlockRegistry::class),
            collectReferences: $app->make(CollectReferences::class),
            connection: $app->make(ConnectionInterface::class),
        ));
        $this->app->bind(SealRevision::class, static fn (Application $app): SealRevision => new SealRevision(
            rows: $app->make(DocumentRows::class),
            authorizer: $app->make(ContentAuthorizer::class),
            accessChecker: $app->make(AccessChecker::class),
            validateDocument: $app->make(ValidateDocument::class),
            collectReferences: $app->make(CollectReferences::class),
            connection: $app->make(ConnectionInterface::class),
        ));
        $this->app->bind(IssuePreview::class, static fn (Application $app): IssuePreview => new IssuePreview(
            $app->make(DocumentRows::class),
            $app->make(BlockRegistry::class),
            $app->make(PreviewTicketStore::class),
            authorizer: $app->make(ContentAuthorizer::class),
            resolveField: $app->make(ResolveField::class),
            previewRegistry: $app->make(BlockPreviewRegistry::class),
        ));
        $this->app->bind(ResolveSelection::class, static fn (Application $app): ResolveSelection => new ResolveSelection(
            $app->make(PreviewTicketStore::class),
            $app->make(DocumentRows::class),
            $app->make(BlockRegistry::class),
            $app->make(ContentAuthorizer::class),
        ));
        $this->app->bind(ContentRoutes::class, static fn (Application $app): ContentRoutes => new ContentRoutes(
            $app->make(SaveDraft::class),
            $app->make(IssuePreview::class),
            $app->make(ResolveSelection::class),
            $app->make(ContentAuthorizer::class),
        ));
        $this->app->bind(ContentManager::class, static fn (Application $app): ContentManager => new ContentManager(
            documents: $app->make(DocumentRepository::class),
            createPage: $app->make(CreatePage::class),
            createMenu: $app->make(CreateMenu::class),
            saveDraft: $app->make(SaveDraft::class),
            sealRevision: $app->make(SealRevision::class),
            workspace: $app->make(PageWorkspace::class),
        ));

        $this->app->singleton(CompileType::class, static fn (): CompileType => new CompileType);
        $this->app->singleton(ProposalImporter::class, static fn (Application $app): ProposalImporter => new ProposalImporter(
            $app->make(CompileType::class),
        ));
        $this->app->singleton(BlueprintTypeGenerator::class, static fn (): BlueprintTypeGenerator => new BlueprintTypeGenerator);
        $this->app->singleton(BlueprintRegistry::class, static function (Application $app): BlueprintRegistry {
            $registry = new BlueprintRegistry;
            if (function_exists('base_path')) {
                $registry->discoverFromDirectory(base_path('studio/content-types'));
            }

            return $registry;
        });
        $this->app->scoped(BlueprintRepository::class, static fn (Application $app): BlueprintRepository => new BlueprintRepository(
            $app->make(ConnectionInterface::class),
        ));
        $this->app->scoped(DocumentManager::class, static fn (Application $app): DocumentManager => new DocumentManager(
            $app->make(ConnectionInterface::class),
        ));

        $this->app->bind(InspectBlueprintsOperation::class, static fn (Application $app): InspectBlueprintsOperation => new InspectBlueprintsOperation(
            registry: $app->make(BlueprintRegistry::class),
            typeGenerator: $app->make(BlueprintTypeGenerator::class),
        ));
        $this->app->bind(ListPagesOperation::class, static fn (Application $app): ListPagesOperation => new ListPagesOperation(
            contexts: $app->make(ContextStateHolder::class),
            documents: $app->make(DocumentRepository::class),
        ));
        $this->app->bind(GetPageOperation::class, static fn (Application $app): GetPageOperation => new GetPageOperation(
            contexts: $app->make(ContextStateHolder::class),
            documents: $app->make(DocumentRepository::class),
        ));
        $this->app->bind(CreatePageDraftOperation::class, static fn (Application $app): CreatePageDraftOperation => new CreatePageDraftOperation(
            contexts: $app->make(ContextStateHolder::class),
            createPage: $app->make(CreatePage::class),
        ));
        $this->app->bind(SavePageDraftOperation::class, static fn (Application $app): SavePageDraftOperation => new SavePageDraftOperation(
            contexts: $app->make(ContextStateHolder::class),
            saveDraft: $app->make(SaveDraft::class),
        ));
        $this->app->bind(MediaPickerController::class, static fn (Application $app): MediaPickerController => new MediaPickerController(
            accessChecker: $app->make(AccessChecker::class),
            authorizer: $app->make(ContentAuthorizer::class),
            picker: $app->bound(AssetPicker::class) ? $app->make(AssetPicker::class) : null,
            revoke: $app->bound(RevokeAsset::class) ? $app->make(RevokeAsset::class) : null,
            prepareImages: $app->bound(PrepareImages::class) ? $app->make(PrepareImages::class) : null,
        ));
        $this->app->scoped(SavePageSeoOperation::class, static fn (Application $app): SavePageSeoOperation => new SavePageSeoOperation(
            contexts: $app->make(ContextStateHolder::class),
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
            ContentRoutes::registerLazy($router);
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
