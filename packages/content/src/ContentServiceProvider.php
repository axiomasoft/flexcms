<?php

declare(strict_types=1);

namespace FlexCMS\Content;

use FlexCMS\Access\Contracts\AccessChecker;
use FlexCMS\Content\Adapters\ContentDocumentPlacementAdapter;
use FlexCMS\Content\Blueprints\BlueprintRegistry;
use FlexCMS\Content\Blueprints\BlueprintRepository;
use FlexCMS\Content\Blueprints\BlueprintTypeGenerator;
use FlexCMS\Content\Blueprints\Compiler\CompileType;
use FlexCMS\Content\Console\ContentTypesGenerateCommand;
use FlexCMS\Content\Console\MakeBlockCommand;
use FlexCMS\Content\Console\MakeBlueprintCommand;
use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Contracts\SaveTransportHook;
use FlexCMS\Content\Documents\CollectReferences;
use FlexCMS\Content\Documents\DocumentManager;
use FlexCMS\Content\Documents\ValidateDocument;
use FlexCMS\Content\Editing\ImpactPreview;
use FlexCMS\Content\Editing\NoopPrepareImages;
use FlexCMS\Content\Editing\NoopSaveTransportHook;
use FlexCMS\Content\Editing\PageDraftMapper;
use FlexCMS\Content\Editing\PrepareImages;
use FlexCMS\Content\Editing\ResolveField;
use FlexCMS\Content\Editing\SaveDraft as EditingSaveDraft;
use FlexCMS\Content\Editing\SealRevision as EditingSealRevision;
use FlexCMS\Content\Filament\BlockInspector;
use FlexCMS\Content\Filament\ContentPanelContribution;
use FlexCMS\Content\Filament\EditPage;
use FlexCMS\Content\Http\ContentRoutes;
use FlexCMS\Content\Internal\ContentAuthorizer;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Content\Operations\CreatePageDraftOperation;
use FlexCMS\Content\Operations\GetPageOperation;
use FlexCMS\Content\Operations\InspectBlueprintsOperation;
use FlexCMS\Content\Operations\ListPagesOperation;
use FlexCMS\Content\Operations\SavePageDraftOperation;
use FlexCMS\Content\Operations\SavePageSeoOperation;
use FlexCMS\Content\Preview\BlockPreviewRegistry;
use FlexCMS\Content\Preview\IssuePreview;
use FlexCMS\Content\Preview\PreviewTicketStore;
use FlexCMS\Content\Preview\ResolveSelection;
use FlexCMS\Extensions\Contracts\DocumentPlacementPort;
use FlexCMS\Panels\Registry\PanelContributionRegistry;
use FlexCMS\Render\Data\BlockRegistry;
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
        SchemaExtensions::registerProviders($this->app, ...(new ContentModule)->schemaSetProviders());

        if (class_exists(PanelContributionRegistry::class)) {
            $this->app->afterResolving(PanelContributionRegistry::class, static function (PanelContributionRegistry $registry): void {
                $registry->register(ContentPanelContribution::contribution());
            });
        }

        $this->app->bindIf(PrepareImages::class, NoopPrepareImages::class);
        $this->app->singleton(DocumentPlacementPort::class, ContentDocumentPlacementAdapter::class);

        $this->app->singleton(ResolveField::class);
        $this->app->singleton(CollectReferences::class);
        $this->app->singleton(ContentAuthorizer::class);
        $this->app->singleton(SaveTransportHook::class, NoopSaveTransportHook::class);
        $this->app->singleton(BlockPreviewRegistry::class);
        $this->app->singleton(ImpactPreview::class, static fn (Application $app): ImpactPreview => new ImpactPreview($app->make(ResolveField::class)));
        $this->app->scoped(DocumentRows::class, static fn (): DocumentRows => new DocumentRows);
        $this->app->bind(DocumentRepository::class, static fn (Application $app): DocumentRepository => $app->make(DocumentRows::class));
        $this->app->singleton(PreviewTicketStore::class, static fn (): PreviewTicketStore => new PreviewTicketStore);

        $this->app->bind(ValidateDocument::class, static fn (Application $app): ValidateDocument => new ValidateDocument(
            $app->make(BlockRegistry::class),
            $app->make(ResolveField::class),
        ));
        $this->app->bind(PageDraftMapper::class, static fn (Application $app): PageDraftMapper => new PageDraftMapper(
            $app->make(BlockRegistry::class),
            $app->make(ResolveField::class),
            previewRegistry: $app->make(BlockPreviewRegistry::class),
        ));
        $this->app->bind(SaveDraft::class, static fn (Application $app): SaveDraft => new SaveDraft(
            $app->make(DocumentRows::class),
            $app->make(ValidateDocument::class),
            $app->make(PageDraftMapper::class),
            $app->make(BlockRegistry::class),
            $app->make(ContentAuthorizer::class),
            $app->make(CollectReferences::class),
        ));
        $this->app->bind(SealRevision::class, static fn (Application $app): SealRevision => new SealRevision(
            $app->make(DocumentRows::class),
            $app->make(ValidateDocument::class),
            $app->make(CollectReferences::class),
            $app->make(ContentAuthorizer::class),
        ));
        $this->app->bind(IssuePreview::class, static fn (Application $app): IssuePreview => new IssuePreview(
            $app->make(DocumentRows::class),
            $app->make(BlockRegistry::class),
            $app->make(PreviewTicketStore::class),
            resolveField: $app->make(ResolveField::class),
            authorizer: $app->make(ContentAuthorizer::class),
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
        $this->app->scoped(EditingSaveDraft::class, static fn (Application $app): EditingSaveDraft => new EditingSaveDraft(
            $app->make(ConnectionInterface::class),
            $app->bound(AccessChecker::class) ? $app->make(AccessChecker::class) : null,
        ));
        $this->app->scoped(EditingSealRevision::class, static fn (Application $app): EditingSealRevision => new EditingSealRevision(
            $app->make(ConnectionInterface::class),
            $app->make(CollectReferences::class),
            $app->bound(AccessChecker::class) ? $app->make(AccessChecker::class) : null,
        ));

        $this->app->bind(InspectBlueprintsOperation::class, static fn (Application $app): InspectBlueprintsOperation => new InspectBlueprintsOperation(
            registry: $app->make(BlueprintRegistry::class),
            typeGenerator: $app->make(BlueprintTypeGenerator::class),
        ));
        $this->app->bind(ListPagesOperation::class, static fn (Application $app): ListPagesOperation => new ListPagesOperation(
            documents: $app->make(DocumentRepository::class),
        ));
        $this->app->bind(GetPageOperation::class, static fn (Application $app): GetPageOperation => new GetPageOperation(
            documents: $app->make(DocumentRepository::class),
        ));
        $this->app->bind(CreatePageDraftOperation::class, static fn (Application $app): CreatePageDraftOperation => new CreatePageDraftOperation(
            createPage: $app->make(CreatePage::class),
        ));
        $this->app->bind(SavePageDraftOperation::class, static fn (Application $app): SavePageDraftOperation => new SavePageDraftOperation(
            saveDraft: $app->make(SaveDraft::class),
        ));
        $this->app->scoped(SavePageSeoOperation::class, static fn (Application $app): SavePageSeoOperation => new SavePageSeoOperation(
            connection: $app->make(ConnectionInterface::class),
            saveDraft: $app->make(EditingSaveDraft::class),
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
                MakeBlockCommand::class,
                ContentTypesGenerateCommand::class,
            ]);
        }
    }
}
